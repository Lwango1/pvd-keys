'use strict';

const page = document.body;
const conversationList = document.getElementById('conversation-list');
const messageArea = document.getElementById('chat-messages');

if (conversationList && messageArea) {
  const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
  const form = document.getElementById('send-form');
  const messageInput = document.getElementById('message-input');
  const sendButton = form.querySelector('button[type="submit"]');
  const sendError = document.getElementById('send-error');
  const activeLabel = document.getElementById('active-conversation');
  const connectionIndicator = document.getElementById('connection-indicator');
  const searchInput = document.getElementById('conversation-search');
  let activeConversation = null;
  let lastUpdateId = Number(page.dataset.maxMessageId || 0);
  let lastConversationId = 0;
  const unreadCounts = new Map();
  const renderedIds = new Set();

  function setConnectionState(connected) {
    connectionIndicator.textContent = connected ? 'Connecté' : 'Connexion interrompue';
    connectionIndicator.classList.toggle('offline', !connected);
  }

  function updateUnreadBadges() {
    conversationList.querySelectorAll('.conversation-item').forEach((item) => {
      const count = unreadCounts.get(item.dataset.conversation) || 0;
      const badge = item.querySelector('.unread-badge');
      badge.hidden = count === 0;
      badge.textContent = count > 99 ? '99+' : String(count);
    });
  }

  function appendMessage(message) {
    const id = Number(message.id);
    if (renderedIds.has(id)) return;
    renderedIds.add(id);

    const emptyState = messageArea.querySelector('.empty-state');
    if (emptyState) emptyState.remove();

    const article = document.createElement('article');
    article.className = `message${Number(message.sender_id) === Number(page.dataset.userId) ? ' own' : ''}`;
    article.dataset.messageId = String(id);

    const header = document.createElement('div');
    header.className = 'message-header';
    const sender = document.createElement('strong');
    sender.textContent = message.sender || 'Utilisateur';
    const time = document.createElement('time');
    time.textContent = message.created_at || new Date().toLocaleString();
    header.append(sender, time);
    article.append(header);

    if (message.body) {
      const body = document.createElement('p');
      body.className = 'message-body';
      body.textContent = message.body;
      article.append(body);
    }

    if (message.attachment_name) {
      const file = document.createElement('a');
      file.className = 'attachment-link';
      file.href = `index.php?download=${encodeURIComponent(id)}`;
      file.textContent = `Télécharger : ${message.attachment_name}`;
      file.setAttribute('download', '');
      article.append(file);
    }

    messageArea.append(article);
    messageArea.scrollTop = messageArea.scrollHeight;
  }

  async function loadConversation(conversation) {
    activeConversation = conversation;
    lastConversationId = 0;
    renderedIds.clear();
    unreadCounts.set(conversation, 0);
    updateUnreadBadges();

    const item = conversationList.querySelector(
      `[data-conversation="${CSS.escape(conversation)}"]`,
    );
    activeLabel.textContent = item ? item.dataset.name : 'Conversation';
    messageInput.disabled = false;
    sendButton.disabled = false;
    messageArea.replaceChildren();

    try {
      const response = await fetch(
        `api.php?action=messages&conversation=${encodeURIComponent(conversation)}&after=0`,
        { headers: { Accept: 'application/json' } },
      );
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Impossible de charger les messages.');
      data.messages.forEach((message) => {
        appendMessage(message);
        lastConversationId = Math.max(lastConversationId, Number(message.id));
      });
      if (data.messages.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'empty-state';
        empty.textContent = 'Aucun message pour le moment. Commencez la conversation.';
        messageArea.append(empty);
      }
    } catch (error) {
      showError(error.message);
    }
    messageInput.focus();
  }

  function showError(message) {
    sendError.textContent = message;
    sendError.classList.toggle('visible', Boolean(message));
  }

  conversationList.addEventListener('click', (event) => {
    const item = event.target.closest('.conversation-item');
    if (!item) return;
    conversationList.querySelectorAll('.conversation-item').forEach((entry) => {
      entry.classList.toggle('selected', entry === item);
    });
    if ('Notification' in window && Notification.permission === 'default') {
      Notification.requestPermission();
    }
    showError('');
    loadConversation(item.dataset.conversation);
  });

  searchInput.addEventListener('input', () => {
    const search = searchInput.value.trim().toLocaleLowerCase();
    conversationList.querySelectorAll('.conversation-item').forEach((item) => {
      item.hidden = !item.dataset.name.toLocaleLowerCase().includes(search);
    });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!activeConversation) {
      showError('Choisissez une conversation avant d’envoyer.');
      return;
    }
    const payload = new FormData(form);
    payload.set('conversation', activeConversation);
    payload.set('csrf_token', csrfToken);
    sendButton.disabled = true;
    showError('');
    try {
      const response = await fetch('api.php?action=send', {
        method: 'POST',
        body: payload,
        headers: { Accept: 'application/json' },
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Le message n’a pas été envoyé.');
      const fileInput = form.querySelector('input[type="file"]');
      const file = fileInput.files[0];
      appendMessage({
        id: data.id,
        sender_id: page.dataset.userId,
        sender: document.querySelector('.account span').textContent.split(' · ')[0],
        body: payload.get('body'),
        attachment_name: file ? file.name : null,
        created_at: new Date().toLocaleString(),
      });
      lastConversationId = Math.max(lastConversationId, Number(data.id));
      form.reset();
    } catch (error) {
      showError(error.message);
    } finally {
      sendButton.disabled = false;
      messageInput.focus();
    }
  });

  async function pollUpdates() {
    try {
      const response = await fetch(
        `api.php?action=updates&after=${encodeURIComponent(lastUpdateId)}`,
        { headers: { Accept: 'application/json' }, cache: 'no-store' },
      );
      if (response.status === 401) {
        setConnectionState(false);
        return;
      }
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Erreur de connexion.');
      setConnectionState(true);
      data.updates.forEach((message) => {
        lastUpdateId = Math.max(lastUpdateId, Number(message.id));
        const isVisibleConversation =
          message.conversation === activeConversation && !document.hidden;
        if (message.conversation === activeConversation) {
          appendMessage(message);
          lastConversationId = Math.max(lastConversationId, Number(message.id));
        }
        if (!isVisibleConversation) {
          unreadCounts.set(
            message.conversation,
            (unreadCounts.get(message.conversation) || 0) + 1,
          );
          updateUnreadBadges();
          if ('Notification' in window && Notification.permission === 'granted') {
            new Notification(message.sender, {
              body: message.body || `Fichier reçu : ${message.attachment_name}`,
            });
          }
        }
      });
    } catch (error) {
      setConnectionState(false);
    }
  }

  window.setInterval(pollUpdates, 2500);
}
