<?php
/**
 * Syrian House Supermarket - Single Unified AI Assistant Widget ("أبو النور")
 * Automatically suppresses legacy duplicate #ai-chat-widget from footer.php.
 */
$ai_widget_enabled = ($settings['ai_chat_enabled'] ?? '0') === '1';
$is_admin_page = strpos(basename($_SERVER['PHP_SELF'] ?? ''), 'admin_') === 0;
if (!$ai_widget_enabled || $is_admin_page) {
    return;
}
$ai_store_name = htmlspecialchars($settings['store_name'] ?? 'المنزل السوري');
?>
<style>
    /* Suppress legacy duplicate headset chat widget from footer.php */
    #ai-chat-widget,
    #ai-chat-button,
    #ai-chat-window {
        display: none !important;
        visibility: hidden !important;
        pointer-events: none !important;
    }

    @keyframes sh-typing {
        0%, 80%, 100% { transform: scale(0.65); opacity: 0.35; }
        40% { transform: scale(1); opacity: 1; }
    }
    #sh-ai-root {
        pointer-events: none !important;
    }
    #sh-ai-launcher {
        pointer-events: auto !important;
    }
    #sh-ai-panel {
        transform-origin: bottom left;
        pointer-events: auto;
        transition: opacity 0.22s ease, transform 0.24s cubic-bezier(0.22, 1, 0.36, 1);
    }
    #sh-ai-panel.sh-closed {
        display: none !important;
        opacity: 0;
        pointer-events: none !important;
    }
    body.sh-menu-open #sh-ai-root,
    body.sh-menu-open .sh-floating-dock {
        display: none !important;
        pointer-events: none !important;
    }
    #sh-ai-messages::-webkit-scrollbar { width: 5px; }
    #sh-ai-messages::-webkit-scrollbar-thumb { background: rgba(22, 58, 46, 0.25); border-radius: 99px; }
    .sh-dot { animation: sh-typing 1.3s infinite ease-in-out; }
    .sh-dot:nth-child(2) { animation-delay: 0.16s; }
    .sh-dot:nth-child(3) { animation-delay: 0.32s; }
</style>

<div id="sh-ai-root" class="fixed bottom-[70px] lg:bottom-6 left-3.5 lg:left-6 z-[9995] flex flex-col items-start" dir="rtl">
    <!-- Chat Panel -->
    <div id="sh-ai-panel" class="sh-closed mb-3 w-[calc(100vw-2rem)] sm:w-[376px] max-h-[68vh] sm:max-h-[540px] bg-white rounded-[26px] shadow-[0_24px_60px_-15px_rgba(14,39,30,0.38)] border border-[#163A2E]/15 overflow-hidden flex flex-col">
        <!-- Header -->
        <div class="bg-[#163A2E] text-white px-4 py-3.5 flex items-center justify-between border-b border-[#C89B3C]/30">
            <div class="flex items-center gap-3 min-w-0">
                <div class="relative shrink-0">
                    <div class="w-10 h-10 rounded-2xl bg-[#C89B3C] text-[#0E271E] flex items-center justify-center shadow font-extrabold text-base">
                        <i class="fa-solid fa-sparkles"></i>
                    </div>
                    <span class="absolute -bottom-0.5 -right-0.5 w-3 h-3 bg-emerald-400 border-2 border-[#163A2E] rounded-full"></span>
                </div>
                <div class="min-w-0">
                    <h4 class="font-bold text-sm text-white truncate leading-tight">مساعد <?php echo $ai_store_name; ?></h4>
                    <p class="text-[11px] text-[#DCE6E1] truncate mt-0.5">متصل الآن — بيحكي سوري ومصري</p>
                </div>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
                <button type="button" id="sh-ai-reset" title="محادثة جديدة" class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-white flex items-center justify-center text-xs transition cursor-pointer">
                    <i class="fa-solid fa-rotate-right"></i>
                </button>
                <button type="button" id="sh-ai-close" title="إغلاق" class="w-8 h-8 rounded-full bg-white/10 hover:bg-[#C24B38] text-white flex items-center justify-center text-sm transition cursor-pointer">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>

        <!-- Messages -->
        <div id="sh-ai-messages" class="flex-1 overflow-y-auto p-3.5 space-y-3 bg-[#F4F7F4] text-sm leading-relaxed min-h-[220px]"></div>

        <!-- Quick Suggestions -->
        <div id="sh-ai-chips" class="px-3 py-2 bg-white border-t border-[#163A2E]/10 flex gap-1.5 overflow-x-auto no-scrollbar">
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-[#F4F7F4] hover:bg-[#163A2E] hover:text-white text-[#163A2E] border border-[#163A2E]/15 px-3 py-1.5 rounded-full transition cursor-pointer">شو عندكن أجبان؟</button>
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-[#F4F7F4] hover:bg-[#163A2E] hover:text-white text-[#163A2E] border border-[#163A2E]/15 px-3 py-1.5 rounded-full transition cursor-pointer">كام سعر زيت الزيتون؟</button>
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-[#F4F7F4] hover:bg-[#163A2E] hover:text-white text-[#163A2E] border border-[#163A2E]/15 px-3 py-1.5 rounded-full transition cursor-pointer">وين التوصيل والدفع؟</button>
            <button type="button" class="sh-chip shrink-0 text-[11px] font-semibold bg-[#F4F7F4] hover:bg-[#163A2E] hover:text-white text-[#163A2E] border border-[#163A2E]/15 px-3 py-1.5 rounded-full transition cursor-pointer">اقترحلي فطور شامي</button>
        </div>

        <!-- Input Bar -->
        <form id="sh-ai-form" class="p-2.5 bg-white border-t border-gray-100 flex items-center gap-2">
            <input id="sh-ai-input" type="text" maxlength="500" autocomplete="off"
                   placeholder="اكتب سؤالك سوري أو مصري..."
                   class="flex-1 bg-[#F4F7F4] border border-[#163A2E]/15 focus:border-[#163A2E] focus:bg-white rounded-full px-4 py-2.5 text-xs sm:text-sm outline-none transition text-[#182420] placeholder-[#5B6B65]">
            <button id="sh-ai-send" type="submit"
                    class="w-10 h-10 shrink-0 rounded-full bg-[#163A2E] hover:bg-[#0E271E] text-[#F5DC9B] flex items-center justify-center shadow transition active:scale-95 cursor-pointer"
                    title="إرسال">
                <i class="fa-solid fa-paper-plane text-sm"></i>
            </button>
        </form>
    </div>

    <!-- Compact Single Floating Launcher -->
    <button id="sh-ai-launcher" type="button"
            class="flex items-center gap-2 bg-[#163A2E] hover:bg-[#0E271E] text-white border border-[#C89B3C]/45 pl-3 pr-1.5 py-1.5 rounded-full shadow-[0_10px_24px_-8px_rgba(14,39,30,0.45)] active:scale-95 transition cursor-pointer"
            aria-label="مساعد <?php echo $ai_store_name; ?>">
        <span class="w-8 h-8 rounded-full bg-[#C89B3C] text-[#0E271E] flex items-center justify-center text-xs shadow-inner shrink-0">
            <i class="fa-solid fa-wand-magic-sparkles"></i>
        </span>
        <span class="hidden sm:flex flex-col text-right leading-tight">
            <span class="text-[11px] font-bold text-white"><?php echo $ai_store_name; ?></span>
            <span class="text-[9px] text-[#E8CFA0]">اسألنا سوري أو مصري</span>
        </span>
        <span class="sm:hidden text-[11px] font-bold text-white">مساعد المتجر</span>
    </button>
</div>

<script>
(function () {
    // Also remove any duplicate legacy widget node if rendered later in footer.php
    function removeLegacyChat() {
        const old = document.getElementById('ai-chat-widget');
        if (old) old.remove();
    }
    removeLegacyChat();
    document.addEventListener('DOMContentLoaded', removeLegacyChat);

    const STORAGE_KEY = 'sh_ai_chat_history_v2';
    const panel = document.getElementById('sh-ai-panel');
    const launcher = document.getElementById('sh-ai-launcher');
    const closeBtn = document.getElementById('sh-ai-close');
    const resetBtn = document.getElementById('sh-ai-reset');
    const msgBox = document.getElementById('sh-ai-messages');
    const form = document.getElementById('sh-ai-form');
    const input = document.getElementById('sh-ai-input');
    const sendBtn = document.getElementById('sh-ai-send');
    const chips = document.querySelectorAll('.sh-chip');

    const WELCOME = 'يا مية هلا فيك بـ **<?php echo $ai_store_name; ?>**! أنا مساعد **<?php echo $ai_store_name; ?>**، احكي معي سوري أو مصري وتكرم عينك. شو الغرض اللي عم تدور عليه اليوم؟';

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
        html = html.replace(/\[([^\]]+)\]\(((?:product\.php\?id=\d+|shop\.php(?:\?[^)\s]*)?|track\.php|policies\.php))\)/g,
            '<a href="$2" class="inline-flex items-center gap-1 font-bold text-[#163A2E] underline decoration-[#C89B3C] underline-offset-2 hover:text-[#C24B38] mx-0.5">$1 <i class="fa-solid fa-arrow-up-left-from-square text-[9px]"></i></a>');
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong class="font-bold text-[#0E271E]">$1</strong>');
        html = html.replace(/\n/g, '<br>');
        return html;
    }

    function appendBubble(role, text) {
        const wrap = document.createElement('div');
        wrap.className = 'flex ' + (role === 'user' ? 'justify-start' : 'justify-end');
        const bubble = document.createElement('div');
        if (role === 'user') {
            bubble.className = 'max-w-[84%] rounded-2xl rounded-tr-sm px-3.5 py-2.5 bg-[#163A2E] text-white text-xs sm:text-[13px] shadow-sm';
            bubble.textContent = text;
        } else {
            bubble.className = 'max-w-[88%] rounded-2xl rounded-tl-sm px-3.5 py-2.5 bg-white border border-[#163A2E]/12 text-[#182420] text-xs sm:text-[13px] shadow-sm';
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
        wrap.innerHTML = '<div class="rounded-2xl rounded-tl-sm px-4 py-3 bg-white border border-[#163A2E]/12 shadow-sm flex items-center gap-1.5">' +
            '<span class="sh-dot w-2 h-2 rounded-full bg-[#163A2E]"></span>' +
            '<span class="sh-dot w-2 h-2 rounded-full bg-[#C89B3C]"></span>' +
            '<span class="sh-dot w-2 h-2 rounded-full bg-[#163A2E]"></span></div>';
        msgBox.appendChild(wrap);
        msgBox.scrollTop = msgBox.scrollHeight;
    }

    function hideTyping() {
        const el = document.getElementById('sh-ai-typing');
        if (el) el.remove();
    }

    function renderAll() {
        msgBox.innerHTML = '';
        if (history.length === 0) appendBubble('model', WELCOME);
        else history.forEach(m => appendBubble(m.role, m.text));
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
            const reply = (data && data.reply) ? data.reply : 'تكرم عينك، صار عطل بسيط. جرب تاني!';
            appendBubble('model', reply);
            history.push({ role: 'model', text: reply });
            saveHistory();
        } catch (err) {
            hideTyping();
            appendBubble('model', 'انقطع الاتصال لحظة يا غالي، جرب كمان مرة وتكرم عينك!');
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
            setTimeout(() => input.focus(), 180);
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
