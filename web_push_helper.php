<?php
/**
 * Zero-dependency Web Push (RFC 8291 aes128gcm + RFC 8292 VAPID ES256)
 * for Syrian House POS real background notifications.
 */

if (!function_exists('shBase64UrlEncode')) {
    function shBase64UrlEncode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    function shBase64UrlDecode($data) {
        $pad = strlen($data) % 4;
        if ($pad) $data .= str_repeat('=', 4 - $pad);
        return base64_decode(strtr($data, '-_', '+/'));
    }

    function shEnsurePushTables(PDO $pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS push_subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            endpoint VARCHAR(1024) NOT NULL,
            endpoint_hash CHAR(64) NOT NULL UNIQUE,
            p256dh VARCHAR(255) NOT NULL,
            auth VARCHAR(255) NOT NULL,
            user_agent VARCHAR(255) DEFAULT '',
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    function shGetOrCreateVapidKeys(PDO $pdo) {
        $stmt = $pdo->query("SELECT key_name, setting_value FROM settings WHERE key_name IN ('vapid_public_key', 'vapid_private_pem', 'vapid_subject')");
        $rows = [];
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[$r['key_name']] = $r['setting_value'];
            }
        }
        if (!empty($rows['vapid_public_key']) && !empty($rows['vapid_private_pem'])) {
            return [
                'public' => $rows['vapid_public_key'],
                'private_pem' => $rows['vapid_private_pem'],
                'subject' => !empty($rows['vapid_subject']) ? $rows['vapid_subject'] : 'mailto:admin@syrianhouse.weptron.com',
            ];
        }
        if (!function_exists('openssl_pkey_new')) {
            return null;
        }
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$key) {
            return null;
        }
        $details = openssl_pkey_get_details($key);
        if (!$details || empty($details['ec']['x']) || empty($details['ec']['y'])) {
            return null;
        }
        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $pubRaw = "\x04" . $x . $y;
        $pubB64 = shBase64UrlEncode($pubRaw);

        $privPem = '';
        if (!openssl_pkey_export($key, $privPem) || !$privPem) {
            return null;
        }
        $subject = 'mailto:admin@syrianhouse.weptron.com';
        $save = $pdo->prepare("INSERT INTO settings (key_name, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $save->execute(['vapid_public_key', $pubB64]);
        $save->execute(['vapid_private_pem', $privPem]);
        $save->execute(['vapid_subject', $subject]);

        return ['public' => $pubB64, 'private_pem' => $privPem, 'subject' => $subject];
    }

    function shDerSigToRaw64($der) {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) return false;
        $seqLen = ord($der[$offset++]);
        if ($seqLen & 0x80) $offset += ($seqLen & 0x7f);

        if (ord($der[$offset++]) !== 0x02) return false;
        $rLen = ord($der[$offset++]);
        $r = substr($der, $offset, $rLen);
        $offset += $rLen;

        if (ord($der[$offset++]) !== 0x02) return false;
        $sLen = ord($der[$offset++]);
        $s = substr($der, $offset, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
        $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);
        return $r . $s;
    }

    function shCreateVapidAuthHeader($endpoint, array $vapid) {
        $parts = parse_url($endpoint);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return false;
        $aud = $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . $parts['port'] : '');
        $header = shBase64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $payload = shBase64UrlEncode(json_encode([
            'aud' => $aud,
            'exp' => time() + 43200,
            'sub' => $vapid['subject'],
        ]));
        $signingInput = $header . '.' . $payload;
        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $vapid['private_pem'], OPENSSL_ALGO_SHA256)) {
            return false;
        }
        $rawSig = shDerSigToRaw64($derSig);
        if ($rawSig === false || strlen($rawSig) !== 64) return false;
        $jwt = $signingInput . '.' . shBase64UrlEncode($rawSig);
        return 'vapid t=' . $jwt . ', k=' . $vapid['public'];
    }

    function shRawP256PublicKeyToPem($raw65) {
        if (strlen($raw65) !== 65 || ord($raw65[0]) !== 0x04) return false;
        // X.509 SPKI DER prefix for uncompressed EC prime256v1 public key
        $spkiPrefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $der = $spkiPrefix . $raw65;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    function shHkdfExpand($prk, $info, $length) {
        return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $length);
    }

    function shEncryptWebPushPayload($plaintext, $uaPubB64, $authB64) {
        $uaPub = shBase64UrlDecode($uaPubB64);
        $authSecret = shBase64UrlDecode($authB64);
        if (strlen($uaPub) !== 65 || strlen($authSecret) !== 16) return false;

        $uaPem = shRawP256PublicKeyToPem($uaPub);
        if (!$uaPem) return false;
        $uaKey = openssl_pkey_get_public($uaPem);
        if (!$uaKey) return false;

        $asKey = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$asKey) return false;
        $asDetails = openssl_pkey_get_details($asKey);
        if (!$asDetails || empty($asDetails['ec']['x']) || empty($asDetails['ec']['y'])) return false;
        $asPub = "\x04" . str_pad($asDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT) . str_pad($asDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        if (!function_exists('openssl_pkey_derive')) return false;
        $sharedSecret = openssl_pkey_derive($uaKey, $asKey, 32);
        if ($sharedSecret === false || strlen($sharedSecret) !== 32) return false;

        $salt = random_bytes(16);
        $prkKey = hash_hmac('sha256', $sharedSecret, $authSecret, true);
        $keyInfo = "WebPush: info\x00" . $uaPub . $asPub;
        $ikm = shHkdfExpand($prkKey, $keyInfo, 32);

        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = shHkdfExpand($prk, "Content-Encoding: aes128gcm\x00", 16);
        $nonce = shHkdfExpand($prk, "Content-Encoding: nonce\x00", 12);

        $padded = $plaintext . "\x02"; // Final delimiter byte (RFC 8188)
        $tag = '';
        $cipher = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false || strlen($tag) !== 16) return false;

        return $salt . pack('N', 4096) . chr(strlen($asPub)) . $asPub . $cipher . $tag;
    }

    function shSendWebPushOne(array $sub, array $payloadArr, array $vapid) {
        if (!function_exists('curl_init')) return ['ok' => false, 'code' => 0, 'error' => 'no_curl'];
        $endpoint = $sub['endpoint'] ?? '';
        $authHeader = shCreateVapidAuthHeader($endpoint, $vapid);
        if (!$authHeader) return ['ok' => false, 'code' => 0, 'error' => 'vapid_sign_failed'];

        $json = json_encode($payloadArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $body = shEncryptWebPushPayload($json, $sub['p256dh'] ?? '', $sub['auth'] ?? '');
        if ($body === false) return ['ok' => false, 'code' => 0, 'error' => 'encrypt_failed'];

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: ' . $authHeader,
                'Content-Encoding: aes128gcm',
                'Content-Type: application/octet-stream',
                'TTL: 86400',
                'Urgency: high',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $cerr = curl_error($ch);
        curl_close($ch);

        return ['ok' => ($code >= 200 && $code < 300), 'code' => $code, 'error' => $cerr, 'resp' => substr((string)$resp, 0, 200)];
    }

    function shSendWebPushToAll(PDO $pdo, $title, $body, $url = './pos/', $tag = '') {
        try {
            shEnsurePushTables($pdo);
            $vapid = shGetOrCreateVapidKeys($pdo);
            if (!$vapid) return ['success' => false, 'sent' => 0, 'error' => 'vapid_unavailable'];

            $stmt = $pdo->query("SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE is_active = 1");
            $subs = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if (empty($subs)) return ['success' => true, 'sent' => 0, 'total' => 0];

            $payload = [
                'title' => (string)$title,
                'body' => (string)$body,
                'url' => (string)$url,
                'tag' => $tag !== '' ? (string)$tag : ('sh-order-' . time()),
                'icon' => '/images/store-icon-192.png?v=20261231',
                'badge' => '/images/store-icon-96.png?v=20261231',
            ];

            $sent = 0;
            $failed = 0;
            $deact = $pdo->prepare("UPDATE push_subscriptions SET is_active = 0 WHERE id = ?");
            $lastErr = '';
            foreach ($subs as $sub) {
                $r = shSendWebPushOne($sub, $payload, $vapid);
                if (!empty($r['ok'])) {
                    $sent++;
                } else {
                    $failed++;
                    $lastErr = $r['code'] . ' ' . ($r['error'] ?: $r['resp'] ?? '');
                    if ($r['code'] === 404 || $r['code'] === 410) {
                        $deact->execute([(int)$sub['id']]);
                    }
                }
            }
            return ['success' => ($sent > 0 || $failed === 0), 'sent' => $sent, 'failed' => $failed, 'total' => count($subs), 'last_error' => $lastErr];
        } catch (Throwable $e) {
            return ['success' => false, 'sent' => 0, 'error' => $e->getMessage()];
        }
    }
}
