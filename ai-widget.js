document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('ai-widget');
    if (!root) return;

    const endpoint = root.dataset.endpoint;
    const csrf = root.dataset.csrf;
    const isAdmin = root.dataset.role === 'admin';
    const isFamily = ['parent', 'student'].includes(root.dataset.role);
    const panel = document.getElementById('ai-panel');
    const toggle = document.getElementById('ai-toggle');
    const log = document.getElementById('ai-log');
    const form = document.getElementById('ai-form');
    const input = document.getElementById('ai-input');
    const sendBtn = document.getElementById('ai-send');
    const suggestions = document.getElementById('ai-suggestions');
    const statusDot = document.getElementById('ai-status-dot');
    const statusText = document.getElementById('ai-status-text');
    const count = document.getElementById('ai-count');
    let busy = false;
    let loaded = false;
    let aborter = null;
    let lastFailed = '';

    const ideas = isFamily
        ? ['How is my progress?', 'Make a study plan', 'Explain fractions simply', 'Quiz me on science']
        : isAdmin
            ? ['School analytics', 'Fee defaulters', 'Attendance risk', 'Top performers', 'Mark attendance']
            : ['School analytics', 'Top performers', 'Mark attendance', 'Upcoming exams', 'Draft a guardian message'];

    async function api(body, signal) {
        const res = await fetch(endpoint, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify(body),
            signal,
        });
        let data;
        try { data = await res.json(); } catch { data = { ok: false, error: 'Unexpected server response.' }; }
        return data;
    }

    function scrollDown() { log.scrollTop = log.scrollHeight; }

    /* Safe mini-markdown: **bold**, `code`, • / - bullets. Built with DOM nodes only. */
    function renderRich(el, text) {
        el.textContent = '';
        String(text).split('\n').forEach((line, index) => {
            if (index > 0) el.appendChild(document.createElement('br'));
            const parts = line.split(/(\*\*[^*]+\*\*|`[^`]+`)/g);
            parts.forEach((part) => {
                if (part.startsWith('**') && part.endsWith('**')) {
                    const strong = document.createElement('strong');
                    strong.textContent = part.slice(2, -2);
                    el.appendChild(strong);
                } else if (part.startsWith('`') && part.endsWith('`')) {
                    const code = document.createElement('code');
                    code.textContent = part.slice(1, -1);
                    el.appendChild(code);
                } else if (part) {
                    el.appendChild(document.createTextNode(part));
                }
            });
        });
    }

    function addMessage(role, text) {
        const wrap = document.createElement('div');
        wrap.className = 'ai-msg-wrap ai-wrap-' + role;
        const el = document.createElement('div');
        el.className = 'ai-msg ai-' + role;
        if (role === 'assistant') renderRich(el, text); else el.textContent = text;
        wrap.appendChild(el);
        if (role === 'assistant' && text && text !== 'Thinking…') {
            const copy = document.createElement('button');
            copy.type = 'button';
            copy.className = 'ai-copy';
            copy.textContent = 'Copy';
            copy.addEventListener('click', async () => {
                try { await navigator.clipboard.writeText(text); copy.textContent = 'Copied ✓'; }
                catch { copy.textContent = 'Select & copy'; }
                setTimeout(() => { copy.textContent = 'Copy'; }, 1600);
            });
            wrap.appendChild(copy);
        }
        log.appendChild(wrap);
        scrollDown();
        return el;
    }

    function addRetry() {
        const wrap = document.createElement('div');
        wrap.className = 'ai-msg-wrap ai-wrap-system';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'ai-retry';
        button.textContent = '↻ Try again';
        button.addEventListener('click', () => { wrap.remove(); if (lastFailed) sendMessage(lastFailed); });
        wrap.appendChild(button);
        log.appendChild(wrap);
        scrollDown();
    }

    function addCard(card) {
        const el = document.createElement('div');
        el.className = 'ai-card';
        const title = document.createElement('strong');
        title.textContent = card.title;
        const list = document.createElement('ul');
        (card.rows || []).forEach((r) => {
            const li = document.createElement('li');
            li.textContent = r;
            list.appendChild(li);
        });
        const actions = document.createElement('div');
        actions.className = 'ai-card-actions';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'ai-btn-ghost';
        cancel.textContent = 'Cancel';
        const ok = document.createElement('button');
        ok.type = 'button';
        ok.className = 'ai-btn-main';
        ok.textContent = 'Confirm';
        actions.append(cancel, ok);
        el.append(title, list, actions);
        log.appendChild(el);

        async function decide(action) {
            ok.disabled = cancel.disabled = true;
            ok.textContent = action === 'confirm' ? 'Saving…' : 'Cancelling…';
            const data = await api({ action, id: card.id });
            actions.remove();
            if (data.ok) {
                el.classList.add(action === 'confirm' ? 'ai-done' : 'ai-cancelled');
                addMessage('system', data.message);
                if (data.reload) setTimeout(() => location.reload(), 2500);
            } else {
                el.classList.add('ai-cancelled');
                addMessage('system', data.error || 'Something went wrong.');
            }
        }
        ok.addEventListener('click', () => decide('confirm'));
        cancel.addEventListener('click', () => decide('cancel'));
        scrollDown();
    }

    function renderSuggestions(list) {
        suggestions.innerHTML = '';
        (list || []).forEach((text) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.textContent = text;
            b.addEventListener('click', () => {
                if (/^(add|find|mark|publish|draft)/i.test(text) && !/how many|attendance$|quality|summary|exams$/i.test(text)) {
                    input.value = text + ' ';
                    input.focus();
                    input.dispatchEvent(new Event('input'));
                } else {
                    sendMessage(text);
                }
            });
            suggestions.appendChild(b);
        });
    }

    async function loadStatus() {
        try {
            const data = await api({ action: 'status' });
            if (data.ok) {
                statusDot.classList.toggle('is-online', !!data.online);
                statusDot.classList.toggle('is-offline', !data.online);
                statusText.textContent = data.online
                    ? data.model + (data.local ? ' · private, on this computer' : ' · cloud model')
                    : (data.needs_key ? 'Add your free Groq key in ai-config.php — instant answers work' : 'Model offline — instant answers still work');
            }
        } catch { /* status is best-effort */ }
    }

    async function loadHistory() {
        const data = await api({ action: 'history' });
        loaded = true;
        if (!data.ok) { addMessage('system', data.error || 'Could not load the chat.'); return; }
        if (!data.messages.length) {
            addMessage('assistant', isFamily
                ? 'Hi! Ask me about marks, attendance and fees, or say "make a study plan" and I will help you improve weak subjects step by step.'
                : 'Hi! I am your school analyst: try "school analytics", "attendance risk" or "top performers". I can also add students, mark attendance, manage exams/fees and draft messages.');
            renderSuggestions(ideas);
        }
        data.messages.forEach((m) => {
            addMessage(m.role, m.text);
            (m.pending || []).forEach(addCard);
        });
        const last = data.messages[data.messages.length - 1];
        if (last && last.suggestions && last.suggestions.length) renderSuggestions(last.suggestions);
    }

    function setOpen(open) {
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', String(open));
        sessionStorage.setItem('ai-open', open ? '1' : '0');
        if (open) {
            if (!loaded) { loadHistory(); loadStatus(); }
            input.focus();
        }
    }

    toggle.addEventListener('click', () => setOpen(panel.hidden));
    document.getElementById('ai-close').addEventListener('click', () => setOpen(false));
    document.getElementById('ai-expand').addEventListener('click', () => {
        panel.classList.toggle('ai-panel-wide');
        sessionStorage.setItem('ai-wide', panel.classList.contains('ai-panel-wide') ? '1' : '0');
    });
    if (sessionStorage.getItem('ai-wide') === '1') panel.classList.add('ai-panel-wide');

    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            setOpen(true);
        }
        if (event.key === 'Escape' && !panel.hidden) setOpen(false);
    });

    document.getElementById('ai-clear').addEventListener('click', async () => {
        if (busy) return;
        await api({ action: 'clear' });
        log.innerHTML = '';
        loaded = false;
        loadHistory();
    });

    input.addEventListener('input', () => {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 120) + 'px';
        count.textContent = input.value.length > 500 ? input.value.length + ' / 4000 · ' : '';
    });
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            form.requestSubmit();
        }
    });

    /* Mic: speak instead of typing (English / Urdu).
       Uses the browser's speech recognition (Chrome/Edge; needs HTTPS
       or localhost). Words appear in the box so the user can check
       them before pressing Send — nothing is sent automatically. */
    const mic = document.getElementById('ai-mic');
    const micLang = document.getElementById('ai-mic-lang');
    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    const micLangs = [
        { code: 'en-PK', label: 'EN', name: 'English' },
        { code: 'ur-PK', label: 'اردو', name: 'Urdu' },
    ];
    let micLangIndex = localStorage.getItem('lumina-mic-lang') === 'ur-PK' ? 1 : 0;
    let listening = false;
    let recognition = null;
    let micBaseText = '';

    function paintMicLang() {
        if (micLang) {
            micLang.textContent = micLangs[micLangIndex].label;
            micLang.title = 'Voice language: ' + micLangs[micLangIndex].name + ' (tap to change)';
        }
    }
    paintMicLang();
    if (micLang) {
        micLang.addEventListener('click', () => {
            micLangIndex = (micLangIndex + 1) % micLangs.length;
            localStorage.setItem('lumina-mic-lang', micLangs[micLangIndex].code);
            paintMicLang();
            addMessage('system', 'Voice language: ' + micLangs[micLangIndex].name + '. Tap the mic and speak.');
        });
    }

    function stopListening() {
        listening = false;
        if (mic) {
            mic.classList.remove('is-listening');
            mic.setAttribute('aria-pressed', 'false');
            mic.title = 'Speak instead of typing';
        }
        input.placeholder = 'e.g. Mark Grade 8 A present, Sara absent';
    }

    if (mic) {
        mic.addEventListener('click', () => {
            if (listening && recognition) {
                recognition.stop();
                return;
            }
            if (!SpeechRecognition) {
                addMessage('system', 'Voice typing needs Chrome or Edge. Please open Lumina in Chrome, then tap the mic again.');
                return;
            }
            if (!window.isSecureContext) {
                addMessage('system', 'The mic needs a secure (https) page. Open Lumina with https:// in the address, then tap the mic.');
                return;
            }
            recognition = new SpeechRecognition();
            recognition.lang = micLangs[micLangIndex].code;
            recognition.interimResults = true;
            recognition.continuous = false;
            micBaseText = input.value.trim() ? input.value.trim() + ' ' : '';
            recognition.addEventListener('start', () => {
                listening = true;
                mic.classList.add('is-listening');
                mic.setAttribute('aria-pressed', 'true');
                mic.title = 'Listening… tap to stop';
                input.placeholder = 'Listening… speak now (' + micLangs[micLangIndex].name + ')';
            });
            recognition.addEventListener('result', (event) => {
                const spoken = Array.from(event.results).map((r) => r[0].transcript).join('');
                input.value = micBaseText + spoken;
                input.dispatchEvent(new Event('input'));
            });
            recognition.addEventListener('error', (event) => {
                stopListening();
                if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
                    addMessage('system', 'Microphone is blocked. Tap the lock icon in the browser address bar, allow Microphone, then tap the mic again.');
                } else if (event.error === 'no-speech') {
                    addMessage('system', 'I did not hear anything. Tap the mic and speak close to your phone/computer.');
                } else if (event.error !== 'aborted') {
                    addMessage('system', 'Voice typing stopped (' + event.error + '). Please tap the mic and try again.');
                }
            });
            recognition.addEventListener('end', () => {
                stopListening();
                input.focus();
            });
            try { recognition.start(); } catch { stopListening(); }
        });
    }

    async function sendMessage(text) {
        if (!text || busy) return;
        busy = true;
        lastFailed = '';
        sendBtn.textContent = '■';
        sendBtn.setAttribute('aria-label', 'Stop');
        renderSuggestions([]);
        addMessage('user', text);
        const started = Date.now();
        const typing = addMessage('assistant', 'Thinking…');
        typing.classList.add('ai-typing');
        const ticker = setInterval(() => {
            const seconds = Math.round((Date.now() - started) / 1000);
            if (seconds >= 4) typing.textContent = 'Thinking… ' + seconds + 's';
        }, 1000);

        aborter = new AbortController();
        try {
            const data = await api({ action: 'chat', message: text }, aborter.signal);
            typing.parentElement.remove();
            if (data.ok) {
                addMessage('assistant', data.reply);
                (data.cards || []).forEach(addCard);
                renderSuggestions(data.suggestions || []);
            } else {
                addMessage('system', data.error || 'Something went wrong.');
                lastFailed = text;
                addRetry();
                loadStatus();
            }
        } catch (error) {
            typing.parentElement.remove();
            if (error.name === 'AbortError') {
                addMessage('system', 'Stopped waiting. If the model finishes, the reply will be in the chat history when you reopen it.');
                input.value = text;
            } else {
                addMessage('system', 'Could not reach the server. Check your connection and try again.');
                lastFailed = text;
                addRetry();
            }
        } finally {
            clearInterval(ticker);
            busy = false;
            aborter = null;
            sendBtn.textContent = '→';
            sendBtn.setAttribute('aria-label', 'Send');
            input.focus();
        }
    }

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        if (busy) { if (aborter) aborter.abort(); return; }
        const text = input.value.trim();
        if (!text) return;
        input.value = '';
        input.style.height = 'auto';
        count.textContent = '';
        sendMessage(text);
    });

    if (sessionStorage.getItem('ai-open') === '1') setOpen(true);
});
