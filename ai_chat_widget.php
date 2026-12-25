<?php
/**
 * Floating Syrian-Egyptian AI Assistant Widget ("أبو النور")
 * Included cleanly from header.php on storefront pages.
 */
$ai_widget_enabled = ($settings['ai_chat_enabled'] ?? '0') === '1';
$is_admin_page = strpos(basename($_SERVER['PHP_SELF'] ?? ''), 'admin_') === 0;
if (!$ai_widget_enabled || $is_admin_page) {
    return;
}
$ai_store_name = htmlspecialchars($settings['store_name'] ?? 'المنزل السوري');
?>
<!-- ================= مساعد المنزل السوري الذكي (أبو النور) ================= -->
<style>
    @keyframes sh-ai-pulse {
        0%, 100% { box-shadow: 0 10px 28px rgba(160, 129, 74, 0.35), 0 0 0 0 rgba(212, 175, 55, 0.45); }
        50% { box-shadow: 0 12px 32px rgba(160, 129, 74, 0.45), 0 0 0 10px rgba(212, 175, 55, 0); }
    }
    @keyframes sh-typing {
        0%, 80%, 100% { transform: scale(0.65); opacity: 0.4; }
        40% { transform: scale(1); opacity: 1; }
    }
    #sh-ai-launcher {
        animation: sh-ai-pulse 3s infinite;
    }
    #sh-ai-panel {
        transform-origin: bottom left;
        transition: opacity 0.25s ease, transform 0.25s cubic-bezier(0.22, 1, 0.36, 1);
    }
    #sh-ai-panel.sh-closed {
        opacity: 0;
        transform: scale(0.88) translateY(18px);
        pointer-events: none;
    }
    #sh-ai-messages::-webkit-scrollbar { width: 5px; }
    #sh-ai-messages::-webkit-scrollbar-thumb { background: #D4AF37aa; border-radius: 99px; }
    .sh-dot { animation: sh-typing 1.3s infinite ease-in-out; }
    .sh-dot:nth-child(2) { animation-delay: 0.16s; }
    .sh-dot:nth-child(3) { animation-delay: 0.32s; }
</style>

<div id="sh-ai-root" class="fixed bottom-20 lg:bottom-6 left-4 lg:left-6 z-[9990] flex flex-col items-start" dir="rtl">
    <!-- Chat Panel -->
    <div id="sh-ai-panel" class="sh-closed mb-3 w-[calc(100vw-2rem)] sm:w-[370px] max-h-[72vh] sm:max-h-[540px] bg-white rounded-3xl shadow-2xl border border-[#D4AF37]/30 overflow-hidden flex flex-col">
        <!-- Header -->
        <div class="bg-gradient-to-l from-[#141413] via-[#1f1c16] to-[#2e2412] text-white px-4 py-3.5 flex items-center justify-between border-b border-[#D4AF37]/35">
            <div class="flex items-center gap-3 min-w-0">
                <div class="relative shrink-0">
                    <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[#F3D87B] via-[#D4AF37] to-[#8C6A28] text-[#141413] flex items-center justify-center shadow-lg font-extrabold text-lg">
                        <i class="fa-solid fa-store"></i>
                    </div>
                    <span class="absolute -bottom-0.5 -right-0.5 w-3.5 h-3.5 bg-emerald-400 border-2 border-[#1f1c16] rounded-full"></span>
                </div>
                <div class="min-w-0">
                    <h4 class="font-bold text-sm text-[#F7E5A9] truncate leading-tight">أبو النور • مساعد <?php echo $ai_store_name; ?></h4>
                    <p class="text-[11px] text-gray-300 truncate mt-0.5">متصل الآن • بيحكي سوري ومصري</p>
                </div>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button" id="sh-ai-reset" title="محادثة جديدة" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-gray-200 flex items-center justify-center text-xs transition cursor-pointer">
                    <i class="fa-solid fa-rotate-right"></i>
                </button>
                <button type="button" id="sh-ai-close" title="إغلاق" class="w-8 h-8 rounded-full bg-white/10 hover:bg-red-500/80 text-white flex items-center justify-center text-sm transition cursor-pointer">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>

        <!-- Messages -->
        <div id="sh-ai-messages" class="flex-1 overflow-y-auto p-3.5 space-y-3 bg-[#FAF8F5] text-sm leading-relaxed min-h-[240px]"></div>

        <!-- Quick Suggestions -->
        <div id="sh-ai-chips" class="px-3 py-2 bg-[#F4EFE6] border-t border-[#D4AF37]/15 flex gap-1.5 overflow-x-auto no-scrollbar">
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-white hover:bg-[#D4AF37] hover:text-white text-[#6D5320] border border-[#D4AF37]/30 px-2.5 py-1 rounded-full transition cursor-pointer">شو عندكن أجبان؟</button>
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-white hover:bg-[#D4AF37] hover:text-white text-[#6D5320] border border-[#D4AF37]/30 px-2.5 py-1 rounded-full transition cursor-pointer">كام سعر زيت الزيتون؟</button>
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-white hover:bg-[#D4AF37] hover:text-white text-[#6D5320] border border-[#D4AF37]/30 px-2.5 py-1 rounded-full transition cursor-pointer">إزاي بيتم التوصيل؟</button>
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-white hover:bg-[#D4AF37] hover:text-white text-[#6D5320] border border-[#D4AF37]/30 px-2.5 py-1 rounded-full transition cursor-pointer">اقترحلي فطور شامي</button>
        </div>

        <!-- Input Bar -->
        <form id="sh-ai-form" class="p-2.5 bg-white border-t border-gray-100 flex items-center gap-2">
            <input id="sh-ai-input" type="text" maxlength="500" autocomplete="off"
                   placeholder="اسأل أبو النور سوري أو مصري..."
                   class="flex-1 bg-[#FAF8F5] border border-[#D4AF37]/25 focus:border-[#D4AF37] rounded-2xl px-3.5 py-2.5 text-xs sm:text-sm outline-none transition text-gray-800 placeholder-gray-400">
            <button id="sh-ai-send" type="submit"
                    class="w-10 h-10 shrink-0 rounded-2xl bg-gradient-to-br from-[#D4AF37] to-[#8C6A28] hover:from-[#e0bf4c] hover:to-[#a07a32] text-white flex items-center justify-center shadow-md transition active:scale-95 cursor-pointer"
                    title="إرسال">
                <i class="fa-solid fa-paper-plane text-sm"></i>
            </button>
        </form>
    </div>

    <!-- Floating Launcher Button -->
    <button id="sh-ai-launcher" type="button"
            class="flex items-center gap-2.5 bg-gradient-to-l from-[#141413] to-[#2e2412] text-[#F7E5A9] border border-[#D4AF37]/60 pl-4 pr-2.5 py-2 rounded-full shadow-xl hover:scale-105 active:scale-95 transition cursor-pointer"
            aria-label="افتح مساعد المنزل السوري">
        <span class="w-10 h-10 rounded-full bg-gradient-to-br from-[#F3D87B] via-[#D4AF37] to-[#8C6A28] text-[#141413] flex items-center justify-center text-lg shadow-inner">
            <i class="fa-solid fa-wand-magic-sparkles"></i>
        </span>
        <span class="flex flex-col text-right leading-tight">
            <span class="text-xs font-extrabold text-white">أبو النور الذكي</span>
            <span class="text-[10px] text-[#E5C96F] font-semibold">اسألنا سوري أو مصري</span>
        </span>
    </button>
</div>

<script>
(function () {
    const STORAGE_KEY = 'sh_ai_chat_history_v1';
    const panel = document.getElementById('sh-ai-panel');
    const launcher = document.getElementById('sh-ai-launcher');
    const closeBtn = document.getElementById('sh-ai-close');
    const resetBtn = document.getElementById('sh-ai-reset');
    const msgBox = document.getElementById('sh-ai-messages');
    const form = document.getElementById('sh-ai-form');
    const input = document.getElementById('sh-ai-input');
    const sendBtn = document.getElementById('sh-ai-send');
    const chips = document.querySelectorAll('.sh-chip');

    const WELCOME = 'أهلين وسهلين ويا مية مرحبا فيك بـ **<?php echo $ai_store_name; ?>**! أنا **أبو النور**، احكي معي بالسوري أو المصري وتكرم عينك.. عم تدور على شي غرض معيّن ولا بدك اقتراح لفطور أو عشاء شامي؟';

    let history = [];
    try {
        const saved = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || '[]');
        if (Array.isArray(saved)) history = saved.slice(-12);
    } catch (e) {}

    function saveHistory() {
        try { sessionStorage.setItem(STORAGE_KEY, JSON.stringify(history.slice(-12))); } catch (e) {}
    }

    function escapeHtml(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function renderSafeMarkdown(text) {
        let html = escapeHtml(text);
        // Safe relative links: [label](product.php?id=123) or shop.php
        html = html.replace(/\[([^\]]+)\]\(((?:product\.php\?id=\d+|shop\.php(?:\?[^)\s]*)?|track\.php|policies\.php))\)/g,
            '<a href="$2" class="inline-flex items-center gap-1 font-bold text-[#8C6A28] underline decoration-[#D4AF37] underline-offset-2 hover:text-[#141413] mx-0.5">$1 <i class="fa-solid fa-arrow-up-left-from-square text-[9px]"></i></a>');
        // Bold **text**
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong class="font-bold text-[#1f1c16]">$1</strong>');
        // Bullet lines & newlines
        html = html.replace(/\n/g, '<br>');
        return html;
    }

    function appendBubble(role, text, animate = true) {
        const wrap = document.createElement('div');
        wrap.className = 'flex ' + (role === 'user' ? 'justify-start' : 'justify-end') + (animate ? ' animate-fade-in' : '');
        const bubble = document.createElement('div');
        if (role === 'user') {
            bubble.className = 'max-w-[84%] rounded-2xl rounded-tr-sm px-3.5 py-2.5 bg-gradient-to-l from-[#1f1c16] to-[#2e2412] text-white text-xs sm:text-[13px] shadow-sm';
            bubble.textContent = text;
        } else {
            bubble.className = 'max-w-[88%] rounded-2xl rounded-tl-sm px-3.5 py-2.5 bg-white border border-[#D4AF37]/25 text-gray-800 text-xs sm:text-[13px] shadow-sm';
            bubble.innerHTML = renderSafeMarkdown(text);
        }
        wrap.appendChild(bubble);
        msgBox.appendChild(wrap);
        msgBox.scrollTop = msgBox.scrollHeight;
    }

    function showTyping() {
        const wrap = document.createElement('div');
        wrap.id = 'sh-ai-typing';
        wrap.className = 'flex justify-end';
        wrap.innerHTML = '<div class="rounded-2xl rounded-tl-sm px-4 py-3 bg-white border border-[#D4AF37]/25 shadow-sm flex items-center gap-1.5">' +
            '<span class="sh-dot w-2 h-2 rounded-full bg-[#D4AF37]"></span>' +
            '<span class="sh-dot w-2 h-2 rounded-full bg-[#D4AF37]"></span>' +
            '<span class="sh-dot w-2 h-2 rounded-full bg-[#D4AF37]"></span></div>';
        msgBox.appendChild(wrap);
        msgBox.scrollTop = msgBox.scrollHeight;
    }

    function hideTyping() {
        const el = document.getElementById('sh-ai-typing');
        if (el) el.remove();
    }

    function renderAll() {
        msgBox.innerHTML = '';
        if (history.length === 0) {
            appendBubble('model', WELCOME, false);
        } else {
            history.forEach(m => appendBubble(m.role, m.text, false));
        }
    }

    let isSending = false;
    async function sendMessage(rawText) {
        const text = String(rawText || '').trim();
        if (!text || isSending) return;
        isSending = true;
        sendBtn.disabled = true;
        input.value = '';

        appendBubble('user', text);
        const priorHistory = history.slice(-6);
        history.push({ role: 'user', text });
        saveHistory();
        showTyping();

        try {
            const resp = await fetch('ajax_chat.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ message: text, history: priorHistory })
            });
            const data = await resp.json();
            hideTyping();
            const reply = (data && data.reply) ? data.reply : 'تكرم عينك، صار عطل بسيط. جرب ابعتلي تاني!';
            appendBubble('model', reply);
            history.push({ role: 'model', text: reply });
            saveHistory();
        } catch (err) {
            hideTyping();
            const fallback = 'يا غالي انقطع الاتصال لحظة، جرب كمان مرة وتكرم عينك!';
            appendBubble('model', fallback);
        } finally {
            isSending = false;
            sendBtn.disabled = false;
            input.focus();
        }
    }

    launcher.addEventListener('click', () => {
        panel.classList.toggle('sh-closed');
        if (!panel.classList.contains('sh-closed')) {
            renderAll();
            setTimeout(() => input.focus(), 200);
        }
    });
    closeBtn.addEventListener('click', () => panel.classList.add('sh-closed'));
    resetBtn.addEventListener('click', () => {
        history = [];
        saveHistory();
        renderAll();
    });
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        sendMessage(input.value);
    });
    chips.forEach(chip => chip.addEventListener('click', () => sendMessage(chip.textContent)));

    renderAll();
})();
</script>
