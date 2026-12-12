(() => {
  'use strict';

  const currentScript = document.currentScript;
  const scriptSrc = currentScript ? currentScript.src : '';
  const defaultBase = scriptSrc
    ? new URL('../api/', scriptSrc).href.replace(/\/$/, '')
    : '../api';

  const userConfig = window.SmartFAQConfig || {};
  const apiBase = (
    (currentScript && currentScript.dataset.api) ||
    (currentScript && currentScript.dataset.apiBase) ||
    userConfig.apiBase ||
    defaultBase
  ).replace(/\/$/, '');

  const botName =
    (currentScript && currentScript.dataset.botName) ||
    userConfig.botName ||
    'SmartFAQ Assistant';

  const defaultCategories = ['Account', 'Billing', 'Security', 'Support', 'Developers'];
  const welcomeMessage = 'Hi there! Ask me anything about accounts, billing, security, or support—or choose a topic below.';

  const STORAGE_KEY = 'sfc_session_token';
  let sessionToken = localStorage.getItem(STORAGE_KEY) || '';
  if (!sessionToken) {
    sessionToken = generateToken();
    localStorage.setItem(STORAGE_KEY, sessionToken);
  }

  const state = {
    isOpen: false,
    isEscalating: false,
    isSending: false,
    isEscalated: false,
    lastMessageId: 0,
    pollTimer: null,
    wasClosed: false,
    messageVersion: 0,
  };

  let initialStatePromise;
  ensureStylesheet(scriptSrc);
  const els = buildWidget();
  bindEvents();
  initialStatePromise = loadInitialState();

  function generateToken() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID().replace(/-/g, '');
    }
    return 'sfc_' + Math.random().toString(36).slice(2) + Date.now().toString(36);
  }

  function messageText(value) {
    if (typeof value === 'string') {
      return value;
    }
    if (value && typeof value === 'object' && typeof value.body === 'string') {
      return value.body;
    }
    return '';
  }

  function ensureStylesheet(src) {
    if (!src) return;
    const cssHref = new URL('chatbot.css', src).href;
    const alreadyLoaded = Array.from(document.querySelectorAll('link[rel="stylesheet"]')).some(
      (link) => link.href === cssHref || link.getAttribute('href')?.endsWith('chatbot.css')
    );
    if (!alreadyLoaded) {
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = cssHref;
      document.head.appendChild(link);
    }
  }

  function buildWidget() {
    const root = document.createElement('div');
    root.className = 'sfc-root';
    root.setAttribute('data-sfc-widget', 'true');

    root.innerHTML = `
      <button
        type="button"
        class="sfc-launcher"
        aria-label="Open support chat"
        aria-expanded="false"
        aria-controls="sfc-chat-window"
      >
        <svg class="sfc-launcher-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
        </svg>
        <span>Help</span>
        <span class="sfc-launcher-dot" aria-hidden="true"></span>
      </button>

      <section
        id="sfc-chat-window"
        class="sfc-window"
        role="dialog"
        aria-label="${escapeHtml(botName)}"
        aria-hidden="true"
      >
        <header class="sfc-header">
          <div class="sfc-header-info">
            <div class="sfc-avatar" aria-hidden="true">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="12" cy="12" r="9"></circle>
                <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
              </svg>
            </div>
            <div class="sfc-title-group">
              <h2 class="sfc-title">${escapeHtml(botName)}</h2>
              <div class="sfc-status">
                <span class="sfc-status-dot" aria-hidden="true"></span>
                <span>Online</span>
              </div>
            </div>
          </div>

          <button type="button" class="sfc-close-btn" aria-label="Close chat">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <line x1="18" y1="6" x2="6" y2="18"></line>
              <line x1="6" y1="6" x2="18" y2="18"></line>
            </svg>
          </button>
        </header>

        <div class="sfc-body">
          <div class="sfc-messages" aria-live="polite" aria-relevant="additions">
            <div class="sfc-skeleton-stack" aria-hidden="true">
              <div class="sfc-skeleton"></div>
              <div class="sfc-skeleton sfc-skeleton--short"></div>
            </div>
          </div>

          <div class="sfc-quick-area">
            <div class="sfc-chips" role="list" aria-label="Common FAQ topics"></div>
            <div class="sfc-handoff-row">
              <button type="button" class="sfc-escalate-link">
                Talk to a human
              </button>
              <button type="button" class="sfc-new-chat-btn" hidden>
                Start a new AI chat
              </button>
            </div>
          </div>

          <form class="sfc-composer" novalidate>
            <label for="sfc-message-input" class="sfc-sr-only">Type your question</label>
            <input
              id="sfc-message-input"
              class="sfc-input"
              type="text"
              placeholder="Ask a question..."
              autocomplete="off"
              maxlength="1000"
            />
            <button type="submit" class="sfc-send-btn">Send</button>
          </form>

          <div class="sfc-sheet" aria-hidden="true">
            <div class="sfc-sheet-header">
              <h3 class="sfc-sheet-title">Talk to a human</h3>
              <button type="button" class="sfc-back-btn">Back to chat</button>
            </div>
            <p class="sfc-sheet-subtitle">
              Share your details and our support team will follow up on your conversation.
            </p>
            <form class="sfc-ticket-form" novalidate>
              <div class="sfc-field">
                <label class="sfc-label" for="sfc-ticket-name">Your name</label>
                <input id="sfc-ticket-name" name="visitor_name" class="sfc-input" type="text" required placeholder="Alex Morgan" />
              </div>
              <div class="sfc-field">
                <label class="sfc-label" for="sfc-ticket-email">Email address</label>
                <input id="sfc-ticket-email" name="visitor_email" class="sfc-input" type="email" required placeholder="alex@example.com" />
              </div>
              <div class="sfc-field">
                <label class="sfc-label" for="sfc-ticket-subject">Subject</label>
                <input id="sfc-ticket-subject" name="subject" class="sfc-input" type="text" required placeholder="How can we help?" />
              </div>
              <div class="sfc-field">
                <label class="sfc-label" for="sfc-ticket-notes">Additional details</label>
                <textarea id="sfc-ticket-notes" name="details" class="sfc-textarea" placeholder="Add any helpful context..."></textarea>
              </div>
              <div class="sfc-form-error" hidden></div>
              <div class="sfc-field">
                <button type="submit" class="sfc-submit-btn">Create support ticket</button>
              </div>
            </form>
          </div>
        </div>
      </section>
    `;

    document.body.appendChild(root);

    return {
      root,
      launcher: root.querySelector('.sfc-launcher'),
      window: root.querySelector('.sfc-window'),
      closeBtn: root.querySelector('.sfc-close-btn'),
      messages: root.querySelector('.sfc-messages'),
      chips: root.querySelector('.sfc-chips'),
      escalateLink: root.querySelector('.sfc-escalate-link'),
      newChatBtn: root.querySelector('.sfc-new-chat-btn'),
      composer: root.querySelector('.sfc-composer'),
      input: root.querySelector('#sfc-message-input'),
      sendBtn: root.querySelector('.sfc-send-btn'),
      sheet: root.querySelector('.sfc-sheet'),
      backBtn: root.querySelector('.sfc-back-btn'),
      ticketForm: root.querySelector('.sfc-ticket-form'),
      ticketError: root.querySelector('.sfc-form-error'),
      ticketSubmit: root.querySelector('.sfc-submit-btn'),
    };
  }

  function bindEvents() {
    els.launcher.addEventListener('click', () => openWindow());
    els.closeBtn.addEventListener('click', () => closeWindow());

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape' && state.isOpen) {
        if (state.isEscalating) {
          toggleEscalation(false);
        } else {
          closeWindow();
        }
      }
    });

    els.composer.addEventListener('submit', (event) => {
      event.preventDefault();
      const text = els.input.value.trim();
      if (!text || state.isSending) return;
      sendUserMessage(text);
    });

    els.escalateLink.addEventListener('click', () => toggleEscalation(true));
    els.newChatBtn.addEventListener('click', startNewChat);
    els.backBtn.addEventListener('click', () => toggleEscalation(false));

    els.ticketForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      await submitTicket();
    });
  }

  function openWindow() {
    if (state.wasClosed && els.messages.childElementCount === 0) {
      appendMessage({
        sender_type: 'bot',
        content: state.isEscalated
          ? 'This conversation is with a support agent. Start a new AI chat to ask another question.'
          : welcomeMessage,
        created_at: new Date().toISOString(),
      });
    }
    state.wasClosed = false;
    state.isOpen = true;
    els.window.classList.add('sfc-window--open');
    els.window.setAttribute('aria-hidden', 'false');
    els.launcher.classList.add('sfc-launcher--hidden');
    els.launcher.setAttribute('aria-expanded', 'true');
    setTimeout(() => {
      if (!state.isEscalating) {
        els.input.focus();
      }
    }, 180);
  }

  function closeWindow() {
    state.isOpen = false;
    state.wasClosed = true;
    state.messageVersion += 1;
    els.messages.replaceChildren();
    els.window.classList.remove('sfc-window--open');
    els.window.setAttribute('aria-hidden', 'true');
    els.launcher.classList.remove('sfc-launcher--hidden');
    els.launcher.setAttribute('aria-expanded', 'false');
    els.launcher.focus();
  }

  function toggleEscalation(open) {
    state.isEscalating = open;
    els.sheet.classList.toggle('sfc-sheet--open', open);
    els.sheet.setAttribute('aria-hidden', open ? 'false' : 'true');

    if (open) {
      els.ticketError.hidden = true;
      const firstInput = els.ticketForm.querySelector('input');
      if (firstInput) setTimeout(() => firstInput.focus(), 160);
    } else {
      setTimeout(() => els.input.focus(), 160);
    }
  }

  async function loadInitialState() {
    const messageVersion = state.messageVersion;
    renderChips(defaultCategories);

    try {
      els.messages.innerHTML = '';

      const histRes = await fetch(`${apiBase}/chat.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'history',
          session_token: sessionToken,
        }),
      });
      if (messageVersion !== state.messageVersion) return;

      if (histRes.ok) {
        const histData = await histRes.json();
        if (messageVersion !== state.messageVersion) return;
        if (Array.isArray(histData.messages) && histData.messages.length > 0) {
          histData.messages.forEach((msg) => appendServerMessage(msg));
          if (histData.status === 'waiting' || histData.status === 'with_agent') {
            state.isEscalated = true;
            startAgentPolling();
            setWaitingMode();
          }
          return;
        }
      }
    } catch (_) {
      if (messageVersion !== state.messageVersion) return;
      els.messages.innerHTML = '';
    }

    if (messageVersion !== state.messageVersion) return;
    appendMessage({
      sender_type: 'bot',
      content: welcomeMessage,
      created_at: new Date().toISOString(),
    });
  }

  function renderChips(categories) {
    els.chips.innerHTML = '';
    categories.forEach((category) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'sfc-chip';
      btn.setAttribute('role', 'listitem');
      btn.textContent = category;
      btn.addEventListener('click', () => {
        if (!state.isSending) {
          sendUserMessage(`Tell me about ${category}`);
        }
      });
      els.chips.appendChild(btn);
    });
  }

  async function sendUserMessage(text) {
    if (state.isSending || state.isEscalated) {
      return;
    }

    const messageVersion = state.messageVersion;
    state.isSending = true;
    els.input.value = '';
    els.sendBtn.disabled = true;

    if (initialStatePromise) {
      await initialStatePromise;
    }
    if (messageVersion !== state.messageVersion) {
      state.isSending = false;
      els.sendBtn.disabled = false;
      return;
    }

    appendMessage({
      sender_type: 'user',
      content: text,
      created_at: new Date().toISOString(),
    });

    const typingEl = showTypingIndicator();

    let response;
    try {
      response = await fetch(`${apiBase}/chat.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'send',
          session_token: sessionToken,
          message: text,
        }),
      });
    } catch (error) {
      console.error('Chat network failure:', error);
      typingEl.remove();
      if (messageVersion === state.messageVersion) {
        appendMessage({
          sender_type: 'bot',
          content: 'Unable to reach the support server right now. Please try again in a moment.',
          created_at: new Date().toISOString(),
        });
      }
      state.isSending = false;
      els.sendBtn.disabled = false;
      els.input.focus();
      return;
    }

    let rawText;
    try {
      rawText = await response.text();
    } catch (error) {
      console.error('Unable to read chat response:', error);
      typingEl.remove();
      if (messageVersion === state.messageVersion) {
        appendMessage({
          sender_type: 'bot',
          content: 'The server returned a response that could not be read.',
          created_at: new Date().toISOString(),
        });
      }
      state.isSending = false;
      els.sendBtn.disabled = false;
      els.input.focus();
      return;
    }

    let data;
    try {
      data = JSON.parse(rawText);
    } catch (error) {
      console.error('Non-JSON chat response:', rawText.slice(0, 300));
      typingEl.remove();
      if (messageVersion === state.messageVersion) {
        appendMessage({
          sender_type: 'bot',
          content: 'The server returned an unexpected response format',
          created_at: new Date().toISOString(),
        });
      }
      state.isSending = false;
      els.sendBtn.disabled = false;
      els.input.focus();
      return;
    }

    try {
      typingEl.remove();
      if (messageVersion !== state.messageVersion) {
        if (!response.ok && response.status === 409) {
          sessionToken = '';
          try {
            localStorage.removeItem(STORAGE_KEY);
          } catch (_) {}
        } else if (data.session_token) {
          sessionToken = data.session_token;
          localStorage.setItem(STORAGE_KEY, sessionToken);
        }
        return;
      }
      const apiError = data && typeof data === 'object' && data.error && typeof data.error === 'object'
        ? data.error
        : null;
      if (!response.ok) {
        const errorCode = typeof apiError?.code === 'string' ? apiError.code : 'UNKNOWN_ERROR';
        console.error('Chat API error:', errorCode, response.status);
        if (response.status === 409) {
          sessionToken = '';
          try {
            localStorage.removeItem(STORAGE_KEY);
          } catch (_) {}
          appendMessage({
            sender_type: 'bot',
            content: 'This chat has closed. Start a new conversation when you are ready.',
            created_at: new Date().toISOString(),
          });
        } else {
          appendMessage({
            sender_type: 'bot',
            content: errorCode === 'SERVER_ERROR'
              ? 'Something went wrong on our side. Please try again.'
              : (typeof apiError?.message === 'string' ? apiError.message : 'The server returned an error.'),
            created_at: new Date().toISOString(),
          });
        }
      } else if (apiError) {
        appendMessage({
          sender_type: 'bot',
          content: typeof apiError.message === 'string' ? apiError.message : 'The server returned an error.',
          created_at: new Date().toISOString(),
        });
      } else {
        if (data.session_token) {
          sessionToken = data.session_token;
          localStorage.setItem(STORAGE_KEY, sessionToken);
        }

        if (data.reply) {
          appendServerMessage({
            id: data.reply.id,
            sender: data.reply.sender || 'bot',
            body: data.reply.body,
            created_at: data.reply.created_at,
          });
        }

        if (data.escalate) {
          state.isEscalated = false;
          appendMessage({
            sender_type: 'system',
            content: 'Need more help? Click "Talk to a human" below to open a support ticket.',
          });
        }
      }
    } catch (error) {
      console.error('Chat response rendering failure:', error);
      typingEl.remove();
      appendMessage({
        sender_type: 'bot',
        content: 'A widget error occurred while showing the response.',
        created_at: new Date().toISOString(),
      });
    } finally {
      state.isSending = false;
      els.sendBtn.disabled = false;
      if (state.isOpen) els.input.focus();
    }
  }

  async function submitTicket() {
    const formData = new FormData(els.ticketForm);
    const name = String(formData.get('visitor_name') || '').trim();
    const email = String(formData.get('visitor_email') || '').trim();

    if (!name || !email) {
      showFormError('Please fill in your name and email address.');
      return;
    }

    els.ticketError.hidden = true;
    els.ticketSubmit.disabled = true;
    els.ticketSubmit.textContent = 'Submitting...';

    try {
      const response = await fetch(`${apiBase}/create_ticket.php`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          session_token: sessionToken,
          name,
          email,
        }),
      });

      const data = await response.json();
      if (!response.ok || data.error) {
        showFormError(data.error || 'Could not create ticket. Please try again.');
        return;
      }

      state.isEscalated = true;
      startAgentPolling();
      showTicketSuccess(data.ticket_number || 'NEW');
      setWaitingMode();
    } catch (_) {
      showFormError('Network error while creating your ticket. Please try again.');
    } finally {
      els.ticketSubmit.disabled = false;
      els.ticketSubmit.textContent = 'Create support ticket';
    }
  }

  function showFormError(message) {
    els.ticketError.textContent = message;
    els.ticketError.hidden = false;
  }

  function showTicketSuccess(ticketNumber) {
    const existingBody = els.sheet.querySelector('.sfc-ticket-form');
    const existingSubtitle = els.sheet.querySelector('.sfc-sheet-subtitle');
    if (existingBody) existingBody.hidden = true;
    if (existingSubtitle) existingSubtitle.hidden = true;

    let successBox = els.sheet.querySelector('.sfc-success');
    if (!successBox) {
      successBox = document.createElement('div');
      successBox.className = 'sfc-success';
      els.sheet.appendChild(successBox);
    }

    successBox.innerHTML = `
      <div class="sfc-check-circle" aria-hidden="true">
        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
          <polyline points="20 6 9 17 4 12"></polyline>
        </svg>
      </div>
      <h4 class="sfc-success-title">Ticket created</h4>
      <span class="sfc-ticket-pill">Reference #${escapeHtml(ticketNumber)}</span>
      <p class="sfc-success-copy">
        A human support agent has received your conversation and will reply here or by email shortly.
      </p>
      <button type="button" class="sfc-submit-btn" data-sfc-return>Return to conversation</button>
    `;

    successBox.querySelector('[data-sfc-return]')?.addEventListener('click', () => {
      toggleEscalation(false);
    });

    appendMessage({
      sender_type: 'system',
      content: `Support ticket #${ticketNumber} created. Our team will reply soon.`,
    });
  }

  function setWaitingMode() {
    els.input.disabled = true;
    els.sendBtn.disabled = true;
    els.chips.querySelectorAll('button').forEach((button) => {
      button.disabled = true;
    });
    els.escalateLink.hidden = true;
    els.newChatBtn.hidden = false;
    appendMessage({
      sender_type: 'system',
      content: 'This conversation is with a support agent. Start a new AI chat to ask another question.',
    });
  }

  function startNewChat() {
    if (state.pollTimer) {
      clearInterval(state.pollTimer);
      state.pollTimer = null;
    }

    sessionToken = generateToken();
    localStorage.setItem(STORAGE_KEY, sessionToken);
    state.isEscalated = false;
    state.isSending = false;
    state.lastMessageId = 0;
    els.messages.innerHTML = '';
    els.input.disabled = false;
    els.sendBtn.disabled = false;
    els.chips.querySelectorAll('button').forEach((button) => {
      button.disabled = false;
    });
    els.escalateLink.hidden = false;
    els.newChatBtn.hidden = true;
    appendMessage({
      sender_type: 'bot',
      content: welcomeMessage,
      created_at: new Date().toISOString(),
    });
    els.input.focus();
  }

  function startAgentPolling() {
    if (state.pollTimer) return;
    state.pollTimer = setInterval(async () => {
      if (!state.isEscalated) return;
      if (!state.isOpen) return;
      try {
        const res = await fetch(`${apiBase}/chat.php`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action: 'poll',
            session_token: sessionToken,
            after_id: state.lastMessageId,
          }),
        });
        if (!res.ok) return;
        const data = await res.json();
        if (data.status === 'closed') {
          state.isEscalated = false;
          clearInterval(state.pollTimer);
          state.pollTimer = null;
          return;
        }
        if (Array.isArray(data.messages)) {
          data.messages.forEach((msg) => {
            appendServerMessage(msg);
          });
        }
      } catch (_) {
        // Ignore transient polling errors
      }
    }, 5000);
  }

  function showTypingIndicator() {
    const el = document.createElement('div');
    el.className = 'sfc-typing';
    el.setAttribute('aria-label', 'Assistant is typing');
    el.innerHTML = `
      <span class="sfc-typing-dot"></span>
      <span class="sfc-typing-dot"></span>
      <span class="sfc-typing-dot"></span>
    `;
    els.messages.appendChild(el);
    scrollToBottom();
    return el;
  }

  function appendServerMessage(msg) {
    if (!msg || typeof msg !== 'object') {
      return;
    }

    const id = Number(msg.id || 0);
    if (id > 0 && id <= state.lastMessageId) {
      return;
    }

    appendMessage({
      id,
      sender_type: msg.sender || msg.sender_type || 'bot',
      content: messageText(msg.body !== undefined ? msg.body : msg.content),
      created_at: msg.created_at,
      agent_name: msg.agent_name,
    });
  }

  function appendMessage(msg) {
    const type = msg.sender_type || 'bot';
    if (msg.id && Number(msg.id) > state.lastMessageId) {
      state.lastMessageId = Number(msg.id);
    }

    const wrapper = document.createElement('div');
    wrapper.className = `sfc-msg sfc-msg--${type}`;

    if (type === 'agent') {
      const meta = document.createElement('div');
      meta.className = 'sfc-msg-meta';
      const badge = document.createElement('span');
      badge.className = 'sfc-agent-badge';
      badge.textContent = 'Agent';
      const name = document.createElement('span');
      name.textContent = msg.agent_name || 'Support Team';
      meta.appendChild(badge);
      meta.appendChild(name);
      wrapper.appendChild(meta);
    }

    const bubble = document.createElement('div');
    bubble.className = 'sfc-bubble';
    bubble.textContent = messageText(msg.content);
    wrapper.appendChild(bubble);

    if (msg.created_at && type !== 'system') {
      const time = document.createElement('div');
      time.className = 'sfc-msg-time';
      time.textContent = formatTime(msg.created_at);
      wrapper.appendChild(time);
    }

    els.messages.appendChild(wrapper);
    scrollToBottom();
  }

  function scrollToBottom() {
    els.messages.scrollTop = els.messages.scrollHeight;
  }

  function formatTime(iso) {
    const timestamp = typeof iso === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(iso)
      ? `${iso.replace(' ', 'T')}Z`
      : iso;
    const date = new Date(timestamp);
    if (Number.isNaN(date.getTime())) return '';
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }
})();
