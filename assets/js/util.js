/* SIGMA 共通ユーティリティ・状態管理 */
(function () {
  const { reactive } = Vue;

  // ---- グローバル状態 ----
  const state = reactive({
    authChecked: false,
    authenticated: false,
    user: null,
    route: { name: 'dashboard', params: {} },
    tags: [],
    sidebarOpen: false,
  });

  // ---- ルーティング（ハッシュベース） ----
  function parseHash() {
    const hash = location.hash.replace(/^#/, '') || '/';
    const parts = hash.split('/').filter(Boolean);
    const name = parts[0] || '';
    const params = {};
    if (parts[1]) params.id = decodeURIComponent(parts[1]);
    if (parts[1]) params.date = decodeURIComponent(parts[1]);
    if (name === 'search' && parts[1]) params.q = decodeURIComponent(parts.slice(1).join('/'));
    return { name: name || 'dashboard', params };
  }

  function navigate(path) {
    if (location.hash === '#' + path) {
      onHashChange();
    } else {
      location.hash = '#' + path;
    }
  }

  function onHashChange() {
    state.route = parseHash();
    state.sidebarOpen = false;
  }

  window.addEventListener('hashchange', onHashChange);

  // ---- ユーティリティ ----
  const TYPE_LABELS = {
    inbox: 'Inbox', note: 'メモ', journal: '日記', task: 'タスク',
    event: '予定', habit: '習慣', contact: '連絡先', bookmark: 'ブックマーク',
  };
  const TYPE_ICONS = {
    inbox: 'inbox', note: 'file-text', journal: 'book-open', task: 'check-square',
    event: 'calendar', habit: 'repeat', contact: 'user', bookmark: 'bookmark',
  };

  function typeLabel(type) { return TYPE_LABELS[type] || type; }
  function typeIcon(type) { return TYPE_ICONS[type] || 'file'; }

  function esc(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function copy(obj) {
    return obj === undefined ? undefined : JSON.parse(JSON.stringify(obj));
  }

  // UTC ISO -> ローカル表示
  function fmtDateTime(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (isNaN(d)) return '';
    return d.getFullYear() + '/' + pad(d.getMonth() + 1) + '/' + pad(d.getDate()) +
      ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  }
  function fmtDate(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (isNaN(d)) return '';
    return d.getFullYear() + '/' + pad(d.getMonth() + 1) + '/' + pad(d.getDate());
  }
  function fmtTime(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (isNaN(d)) return '';
    return pad(d.getHours()) + ':' + pad(d.getMinutes());
  }
  function pad(n) { return String(n).padStart(2, '0'); }

  // UTC ISO -> datetime-local input 値
  function isoToLocalInput(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    if (isNaN(d)) return '';
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) +
      'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
  }

  // datetime-local input 値 -> UTC ISO
  function localInputToIso(val) {
    if (!val) return null;
    const d = new Date(val);
    if (isNaN(d)) return null;
    return d.toISOString().replace(/\.\d{3}Z$/, 'Z');
  }

  function todayStr() {
    const d = new Date();
    return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
  }

  function normMeta(m) {
    return (m && typeof m === 'object' && !Array.isArray(m)) ? m : {};
  }

  // ---- Markdown レンダリング（[[wikilink]] 対応・XSSサニタイズ済み） ----
  function renderMarkdown(text) {
    if (!text) return '<p class="muted">（内容なし）</p>';
    const withLinks = String(text).replace(/\[\[([^\[\]|]{1,100})\]\]/g, function (m, title) {
      return '[' + title.trim() + '](#wikilink:' + encodeURIComponent(title.trim()) + ')';
    });
    let html;
    if (window.marked) {
      html = marked.parse(withLinks, { breaks: true, gfm: true });
    } else {
      html = '<pre>' + esc(withLinks) + '</pre>';
    }
    if (window.DOMPurify) {
      html = DOMPurify.sanitize(html, {
        ADD_ATTR: ['target'],
        ALLOWED_URI_REGEXP: /^(?:(?:https?|mailto|tel):|[^a-z]|[a-z+.\-]+(?:[^a-z+.\-:]|$))/i,
      });
    }
    return html;
  }

  // レンダリング済みMarkdown内のクリックを処理（wikilink遷移）
  function onMarkdownClick(event) {
    const a = event.target.closest('a');
    if (!a) return;
    const href = a.getAttribute('href') || '';
    if (href.startsWith('#wikilink:')) {
      event.preventDefault();
      openWikilink(decodeURIComponent(href.slice(10)));
    } else if (href.startsWith('http')) {
      a.target = '_blank';
      a.rel = 'noopener noreferrer';
    }
  }

  async function openWikilink(title) {
    try {
      const data = await SigmaApi.get('/items?title_exact=' + encodeURIComponent(title) + '&limit=1');
      const items = data.items || [];
      if (items.length) {
        navigateToItem(items[0]);
        return;
      }
      // 曖昧検索
      const fuzzy = await SigmaApi.get('/items?title_like=' + encodeURIComponent(title) + '&limit=1');
      if ((fuzzy.items || []).length) {
        navigateToItem(fuzzy.items[0]);
        return;
      }
    } catch (e) { /* fallthrough */ }
    if (confirm('「' + title + '」は存在しません。新規メモとして作成しますか？')) {
      try {
        const item = await SigmaApi.post('/items', { type: 'note', title: title, body: '' });
        navigateToItem(item);
      } catch (e) {
        alert(e.message);
      }
    }
  }

  function navigateToItem(item) {
    const routes = {
      note: '/notes/' + item.id,
      journal: '/journal/' + (item.journal_date || ''),
      task: '/tasks/' + item.id,
      event: '/calendar/' + item.id,
      habit: '/habits/' + item.id,
      contact: '/contacts/' + item.id,
      bookmark: '/bookmarks/' + item.id,
      inbox: '/inbox/' + item.id,
    };
    navigate(routes[item.type] || '/notes/' + item.id);
  }

  async function refreshTags() {
    try {
      const data = await SigmaApi.get('/tags');
      state.tags = data.items || [];
    } catch (e) { /* ignore */ }
  }

  window.SigmaApp = {
    state,
    navigate,
    onHashChange,
    parseHash,
    typeLabel,
    typeIcon,
    esc,
    copy,
    fmtDateTime,
    fmtDate,
    fmtTime,
    isoToLocalInput,
    localInputToIso,
    todayStr,
    normMeta,
    renderMarkdown,
    onMarkdownClick,
    openWikilink,
    navigateToItem,
    refreshTags,
    onUnauthorized() {
      state.authenticated = false;
      state.user = null;
    },
  };
})();
