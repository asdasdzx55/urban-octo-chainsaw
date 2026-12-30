/**
 * Syrian House POS - Live Online Store Order Notifier (v3.9.0)
 * Polls pending storefront orders every 12s, plays a crisp Web Audio chime,
 * shows a clickable in-app banner, and sends a real Browser / OS Notification.
 */
(function () {
  const STORAGE_KNOWN_KEY = 'sh_pos_known_online_orders_v1';
  const STORAGE_SOUND_KEY = 'sh_pos_notif_sound_v1';
  const POLL_INTERVAL_MS = 12000;

  class OrderNotifier {
    constructor() {
      this.knownIds = new Set();
      this.pendingOrders = [];
      this.initialized = false;
      this.pollTimer = null;
      this.countdownTimer = null;
      this.countdownLeft = 0;
      this.audioCtx = null;
      this.soundEnabled = localStorage.getItem(STORAGE_SOUND_KEY) !== '0';
      this._loadKnownIds();
    }

    _loadKnownIds() {
      try {
        const raw = JSON.parse(localStorage.getItem(STORAGE_KNOWN_KEY) || '[]');
        if (Array.isArray(raw)) {
          raw.slice(-300).forEach(id => this.knownIds.add(Number(id)));
        }
      } catch (e) {}
    }

    _saveKnownIds() {
      try {
        const arr = Array.from(this.knownIds).slice(-300);
        localStorage.setItem(STORAGE_KNOWN_KEY, JSON.stringify(arr));
      } catch (e) {}
    }

    init() {
      // Unlock Web Audio silently on first user interaction
      const unlockAudio = () => {
        try {
          if (!this.audioCtx) {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (Ctx) this.audioCtx = new Ctx();
          }
          if (this.audioCtx && this.audioCtx.state === 'suspended') {
            this.audioCtx.resume().catch(() => {});
          }
        } catch (e) {}
      };
      document.addEventListener('pointerdown', unlockAudio, { once: true, passive: true });
      document.addEventListener('keydown', unlockAudio, { once: true, passive: true });

      // Close popover when clicking outside
      document.addEventListener('click', (e) => {
        const pop = document.getElementById('order-notif-popover');
        const btn = document.getElementById('btn-order-notif');
        const drawerBtn = document.getElementById('btn-drawer-order-notif');
        if (
          pop &&
          !pop.classList.contains('hidden') &&
          !pop.contains(e.target) &&
          (!btn || !btn.contains(e.target)) &&
          (!drawerBtn || !drawerBtn.contains(e.target))
        ) {
          pop.classList.add('hidden');
        }
      });

      this.updateUiState();
      this.poll(true);

      if (this.pollTimer) clearInterval(this.pollTimer);
      this.pollTimer = setInterval(() => this.poll(false), POLL_INTERVAL_MS);

      document.addEventListener('visibilitychange', () => {
        if (!document.hidden) this.poll(false);
      });
      window.addEventListener('focus', () => this.poll(false));
    }

    isAuthenticated() {
      try {
        const overlay = document.getElementById('pos-auth-overlay');
        if (overlay && overlay.classList.contains('flex') && !overlay.classList.contains('hidden')) {
          return false;
        }
      } catch (e) {}
      return true;
    }

    async poll(isInitial = false) {
      if (!window.api || typeof window.api.getWebOrders !== 'function') return;
      if (!this.isAuthenticated()) return;

      try {
        const res = await window.api.getWebOrders('pending', 'storefront');
        if (!res || !res.success || !Array.isArray(res.orders)) return;

        const orders = res.orders;
        this.pendingOrders = orders;

        const newOrders = [];
        orders.forEach(o => {
          const oid = Number(o.id || o.order_id || 0);
          if (!oid) return;
          if (!this.knownIds.has(oid)) {
            this.knownIds.add(oid);
            if (!isInitial && this.initialized) {
              newOrders.push(o);
            }
          }
        });

        this._saveKnownIds();
        this.initialized = true;
        this.updateUiState();

        if (newOrders.length > 0) {
          this.handleNewOrders(newOrders);
        }
      } catch (e) {
        // Silent retry on transient network errors
      }
    }

    handleNewOrders(newOrders) {
      this.playChime();
      const first = newOrders[0];
      const oid = first.order_number || first.id || first.order_id || '';
      const cust = first.customer_name || first.name || 'عميل المتجر';
      const total = parseFloat(first.total || first.total_amount || 0).toFixed(2);
      const title = newOrders.length > 1
        ? `${newOrders.length} طلبات جديدة من المتجر`
        : `طلب جديد من المتجر #${oid}`;
      const body = newOrders.length > 1
        ? `أحدث طلب: ${cust} — ${total} ج.م`
        : `${cust} — الإجمالي: ${total} ج.م`;

      this.showInAppBanner(title, body, false);
      this.sendSystemNotification(title, body);

      // Refresh online orders list if currently open
      if (window.app?.currentView === 'orders' && window.ordersController) {
        try { window.ordersController.loadOrders('pending', 'storefront'); } catch (e) {}
      }
    }

    playChime() {
      if (!this.soundEnabled) return;
      try {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        if (!this.audioCtx) this.audioCtx = new Ctx();
        if (this.audioCtx.state === 'suspended') {
          this.audioCtx.resume().catch(() => {});
        }
        const now = this.audioCtx.currentTime;
        const notes = [523.25, 659.25, 783.99]; // C5 -> E5 -> G5 pleasant chime
        notes.forEach((freq, i) => {
          const osc = this.audioCtx.createOscillator();
          const gain = this.audioCtx.createGain();
          osc.type = 'sine';
          osc.frequency.setValueAtTime(freq, now + i * 0.14);
          gain.gain.setValueAtTime(0.0001, now + i * 0.14);
          gain.gain.exponentialRampToValueAtTime(0.24, now + i * 0.14 + 0.02);
          gain.gain.exponentialRampToValueAtTime(0.0001, now + i * 0.14 + 0.45);
          osc.connect(gain);
          gain.connect(this.audioCtx.destination);
          osc.start(now + i * 0.14);
          osc.stop(now + i * 0.14 + 0.48);
        });
      } catch (e) {}
    }

    async sendSystemNotification(title, body) {
      if (!('Notification' in window)) return;
      if (Notification.permission !== 'granted') return;

      const options = {
        body,
        icon: '../images/store-icon-192.png?v=20261230',
        badge: '../images/store-icon-96.png?v=20261230',
        tag: 'sh-online-order-' + Date.now(),
        renotify: true,
        requireInteraction: true,
        dir: 'rtl',
        lang: 'ar',
        data: { url: './' }
      };

      try {
        if ('serviceWorker' in navigator) {
          const reg = await navigator.serviceWorker.getRegistration();
          if (reg && typeof reg.showNotification === 'function') {
            await reg.showNotification(title, options);
            return;
          }
        }
      } catch (e) {}

      try {
        const n = new Notification(title, options);
        n.onclick = () => {
          window.focus();
          this.openOnlineOrdersView();
          n.close();
        };
      } catch (e) {}
    }

    showInAppBanner(title, body, isTest = false) {
      let wrap = document.getElementById('sh-live-order-banner');
      if (wrap) wrap.remove();

      wrap = document.createElement('div');
      wrap.id = 'sh-live-order-banner';
      wrap.setAttribute('dir', 'rtl');
      wrap.className = 'fixed top-16 left-1/2 -translate-x-1/2 z-[10001] w-[calc(100%-24px)] max-w-md bg-[#231F20] text-white rounded-2xl shadow-2xl border border-[#EFCC7A]/40 p-3.5 flex items-center gap-3 animate-scale-in';
      wrap.innerHTML = `
        <div class="w-10 h-10 rounded-xl bg-[#B92B2F] text-white flex items-center justify-center shrink-0">
          <i data-lucide="bell-ring" class="w-5 h-5"></i>
        </div>
        <div class="min-w-0 flex-1 text-right">
          <div class="text-xs font-black text-white truncate">${title}${isTest ? ' (تجربة)' : ''}</div>
          <div class="text-[11px] text-white/75 truncate mt-0.5">${body}</div>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
          <button type="button" id="sh-banner-open-btn" class="px-2.5 py-1.5 rounded-xl bg-white text-[#231F20] hover:bg-[#F2EFEA] text-[11px] font-bold cursor-pointer">
            عرض
          </button>
          <button type="button" id="sh-banner-close-btn" class="w-7 h-7 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center cursor-pointer" aria-label="إغلاق">
            <i data-lucide="x" class="w-3.5 h-3.5"></i>
          </button>
        </div>
      `;
      document.body.appendChild(wrap);
      if (window.lucide) window.lucide.createIcons({ root: wrap });

      wrap.querySelector('#sh-banner-open-btn')?.addEventListener('click', () => {
        wrap.remove();
        this.openOnlineOrdersView();
      });
      wrap.querySelector('#sh-banner-close-btn')?.addEventListener('click', () => wrap.remove());

      setTimeout(() => {
        const current = document.getElementById('sh-live-order-banner');
        if (current === wrap) current.remove();
      }, 15000);
    }

    openOnlineOrdersView() {
      const pop = document.getElementById('order-notif-popover');
      if (pop) pop.classList.add('hidden');
      if (window.app) {
        window.app.switchView('orders');
        if (typeof window.app.switchDeliveryHubSubTab === 'function') {
          window.app.switchDeliveryHubSubTab('online');
        }
      }
      if (window.ordersController) {
        window.ordersController.loadOrders('pending', 'storefront');
      }
    }

    togglePopover() {
      const pop = document.getElementById('order-notif-popover');
      if (!pop) return;
      pop.classList.toggle('hidden');
      if (!pop.classList.contains('hidden')) {
        this.updateUiState();
        this.poll(false);
        if (window.lucide) window.lucide.createIcons({ root: pop });
      }
    }

    openFromDrawer() {
      if (window.app && typeof window.app.closeDrawerMenu === 'function') {
        window.app.closeDrawerMenu();
      }
      const pop = document.getElementById('order-notif-popover');
      if (!pop) return;
      pop.classList.remove('hidden');
      this.updateUiState();
      this.poll(false);
      if (window.lucide) window.lucide.createIcons({ root: pop });
    }

    async requestPermission() {
      if (!('Notification' in window)) {
        window.app?.showToast('هذا المتصفح لا يدعم إشعارات النظام — التنبيه الداخلي والصوت يعملان', 'warning');
        return;
      }
      try {
        const perm = await Notification.requestPermission();
        this.updateUiState();
        if (perm === 'granted') {
          window.app?.showToast('تم تفعيل إشعارات المتصفح والنظام بنجاح', 'success');
          this.playChime();
        } else {
          window.app?.showToast('لم يتم منح إذن الإشعارات — يمكنك تفعيله من إعدادات المتصفح', 'warning');
        }
      } catch (e) {}
    }

    toggleSound() {
      this.soundEnabled = !this.soundEnabled;
      localStorage.setItem(STORAGE_SOUND_KEY, this.soundEnabled ? '1' : '0');
      this.updateUiState();
      if (this.soundEnabled) this.playChime();
    }

    triggerTestNotification() {
      const title = 'طلب جديد من المتجر #TEST';
      const body = 'هذا إشعار تجريبي للتأكد من الصوت والتنبيه';
      this.playChime();
      this.showInAppBanner(title, body, true);
      if ('Notification' in window && Notification.permission === 'granted') {
        this.sendSystemNotification(title, body);
      } else if ('Notification' in window && Notification.permission === 'default') {
        this.requestPermission().then(() => {
          if (Notification.permission === 'granted') {
            this.sendSystemNotification(title, body);
          }
        });
      }
    }

    scheduleTestInOneMinute() {
      if (this.countdownTimer) {
        clearInterval(this.countdownTimer);
        this.countdownTimer = null;
        this.countdownLeft = 0;
        this.updateUiState();
        window.app?.showToast('تم إلغاء تجربة الإشعار المجدولة', 'info');
        return;
      }
      if ('Notification' in window && Notification.permission === 'default') {
        this.requestPermission();
      }
      this.countdownLeft = 60;
      this.updateUiState();
      window.app?.showToast('تم جدولة إشعار تجريبي بعد 60 ثانية — يمكنك تصغير الصفحة الآن', 'info');
      this.countdownTimer = setInterval(() => {
        this.countdownLeft -= 1;
        if (this.countdownLeft <= 0) {
          clearInterval(this.countdownTimer);
          this.countdownTimer = null;
          this.countdownLeft = 0;
          this.updateUiState();
          this.triggerTestNotification();
        } else {
          this.updateUiState();
        }
      }, 1000);
    }

    updateUiState() {
      const count = this.pendingOrders.length;
      const text = count > 99 ? '99+' : String(count);
      document.querySelectorAll('.sh-notif-badge, #notif-badge-count').forEach(badge => {
        badge.textContent = text;
        badge.classList.toggle('hidden', count === 0);
      });
      const dot = document.getElementById('hamburger-notif-dot');
      if (dot) dot.classList.toggle('hidden', count === 0);

      const permEl = document.getElementById('notif-perm-status');
      const permBtn = document.getElementById('notif-perm-btn');
      if (permEl && permBtn) {
        if (!('Notification' in window)) {
          permEl.textContent = 'تنبيه داخلي فقط';
          permBtn.classList.add('hidden');
        } else if (Notification.permission === 'granted') {
          permEl.textContent = 'إشعارات النظام: مفعّلة';
          permEl.className = 'text-[11px] font-bold text-emerald-700 dark:text-emerald-400';
          permBtn.classList.add('hidden');
        } else if (Notification.permission === 'denied') {
          permEl.textContent = 'محجوبة من المتصفح';
          permEl.className = 'text-[11px] font-bold text-[#B92B2F] dark:text-rose-400';
          permBtn.classList.add('hidden');
        } else {
          permEl.textContent = 'إشعارات النظام غير مفعّلة';
          permEl.className = 'text-[11px] font-bold text-[#6E6561] dark:text-gray-400';
          permBtn.classList.remove('hidden');
        }
      }

      const soundLbl = document.getElementById('notif-sound-label');
      if (soundLbl) {
        soundLbl.textContent = this.soundEnabled ? 'الصوت: مفعّل' : 'الصوت: مكتوم';
      }

      const delayBtn = document.getElementById('notif-delay-test-btn');
      if (delayBtn) {
        delayBtn.textContent = this.countdownLeft > 0
          ? `إلغاء (${this.countdownLeft}ث)`
          : 'تجربة بعد دقيقة';
      }

      const listEl = document.getElementById('order-notif-list');
      if (listEl) {
        if (this.pendingOrders.length === 0) {
          listEl.innerHTML = '<div class="text-center py-5 text-[11px] text-[#6E6561] dark:text-gray-400">لا توجد طلبات متجر جديدة معلّقة حالياً</div>';
        } else {
          listEl.innerHTML = this.pendingOrders.slice(0, 6).map(o => {
            const oid = o.order_number || o.id || '';
            const name = o.customer_name || o.name || 'عميل المتجر';
            const total = parseFloat(o.total || o.total_amount || 0).toFixed(2);
            return `
              <button type="button" onclick="window.orderNotifier.openOnlineOrdersView()" class="w-full text-right p-2.5 rounded-xl bg-[#F7F5F2] hover:bg-[#EFECE6] dark:bg-white/5 dark:hover:bg-white/10 flex items-center justify-between gap-2 transition cursor-pointer">
                <div class="min-w-0">
                  <div class="text-xs font-bold text-[#231F20] dark:text-white truncate">طلب #${oid} — ${name}</div>
                  <div class="text-[10px] text-[#6E6561] dark:text-gray-400 truncate">${o.created_at || 'جديد من المتجر'}</div>
                </div>
                <span class="text-xs font-black font-mono text-[#B92B2F] dark:text-[#EFCC7A] shrink-0">${total} ج.م</span>
              </button>
            `;
          }).join('');
        }
      }
    }
  }

  window.orderNotifier = new OrderNotifier();
  document.addEventListener('DOMContentLoaded', () => {
    setTimeout(() => window.orderNotifier.init(), 800);
  });
})();
