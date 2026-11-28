/* SIGMA メインアプリケーション */
(function () {
  const { createApp, reactive, computed, ref, onMounted } = Vue;
  const A = window.SigmaApp;
  const V = window.SigmaViews;

  const NAV = [
    { hash: '/', label: 'ダッシュボード', icon: 'home' },
    { hash: '/inbox', label: 'Inbox', icon: 'inbox' },
    { hash: '/notes', label: 'メモ・ナレッジ', icon: 'file-text' },
    { hash: '/journal', label: '日記', icon: 'book-open' },
    { hash: '/tasks', label: 'タスク', icon: 'check-square' },
    { hash: '/calendar', label: 'カレンダー', icon: 'calendar' },
    { hash: '/habits', label: '習慣', icon: 'repeat' },
    { hash: '/contacts', label: '連絡先', icon: 'user' },
    { hash: '/bookmarks', label: 'ブックマーク', icon: 'bookmark' },
    { hash: '/files', label: 'ファイル', icon: 'paperclip' },
    { hash: '/settings', label: '設定', icon: 'settings' },
  ];

  const App = {
    components: {
      'login-view': V.LoginView,
      'dashboard-view': V.DashboardView,
      'inbox-view': V.InboxView,
      'notes-view': V.NotesView,
      'journal-view': V.JournalView,
      'tasks-view': V.TasksView,
      'calendar-view': V.CalendarView,
      'habits-view': V.HabitsView,
      'contacts-view': V.ContactsView,
      'bookmarks-view': V.BookmarksView,
      'files-view': V.FilesView,
      'search-view': V.SearchView,
      'settings-view': V.SettingsView,
    },
    template: `
      <div v-if="!state.authChecked" class="boot-loading">SIGMA 起動中…</div>
      <login-view v-else-if="!state.authenticated"></login-view>
      <div v-else class="app-shell">
        <header class="topbar">
          <button type="button" class="menu-btn" @click="state.sidebarOpen = !state.sidebarOpen"><s-icon name="menu" :size="18"></s-icon></button>
          <span class="topbar-logo" @click="navigate('/')">Σ SIGMA</span>
          <div class="topbar-search">
            <input v-model="searchQ" @keydown.enter="doSearch" placeholder="検索 (Ctrl+K)">
          </div>
        </header>
        <div class="app-body">
          <nav class="sidebar" :class="{open: state.sidebarOpen}">
            <a v-for="n in nav" :key="n.hash" href="javascript:void(0)"
              class="nav-link" :class="{active: isActive(n.hash)}"
              @click="navigate(n.hash)">
              <span class="nav-icon"><s-icon :name="n.icon" :size="15"></s-icon></span> {{ n.label }}
            </a>
          </nav>
          <div class="sidebar-overlay" v-if="state.sidebarOpen" @click="state.sidebarOpen = false"></div>
          <main class="main-pane">
            <component :is="currentView" :key="routeKey"></component>
          </main>
        </div>
      </div>
    `,
    setup() {
      const state = A.state;
      const nav = NAV;
      const searchQ = ref('');

      const viewMap = {
        '': 'dashboard-view', dashboard: 'dashboard-view',
        inbox: 'inbox-view', notes: 'notes-view', journal: 'journal-view',
        tasks: 'tasks-view', calendar: 'calendar-view', habits: 'habits-view',
        contacts: 'contacts-view', bookmarks: 'bookmarks-view', files: 'files-view',
        search: 'search-view', settings: 'settings-view',
      };

      const currentView = computed(() => viewMap[state.route.name] || 'dashboard-view');
      const routeKey = computed(() => {
        const p = state.route.params;
        return state.route.name + ':' + (p.id || p.q || '');
      });

      function isActive(hash) {
        const name = state.route.name;
        const target = hash.replace(/^\//, '') || 'dashboard';
        if (target === 'dashboard') return name === '' || name === 'dashboard';
        return name === target;
      }

      function doSearch() {
        const q = searchQ.value.trim();
        if (!q) return;
        A.navigate('/search/' + encodeURIComponent(q));
      }

      async function boot() {
        try {
          const data = await SigmaApi.get('/auth/me');
          if (data && data.authenticated) {
            state.authenticated = true;
            state.user = data.user;
            SigmaApi.csrfToken = data.csrf_token;
            A.refreshTags();
          }
        } catch (e) {
          // 未ログイン
        } finally {
          state.authChecked = true;
        }
      }

      onMounted(() => {
        A.onHashChange();
        boot();
        document.addEventListener('keydown', (e) => {
          if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
            e.preventDefault();
            const input = document.querySelector('.topbar-search input');
            if (input) input.focus();
          }
        });
      });

      return { state, nav, searchQ, currentView, routeKey, isActive, doSearch, navigate: A.navigate };
    },
  };

  const app = createApp(App);
  app.component('s-icon', {
    props: { name: { type: String, required: true }, size: { type: [Number, String], default: 16 } },
    computed: {
      html() { return window.SigmaIcons.svg(this.name, Number(this.size) || 16); },
    },
    template: '<span class="s-icon" v-html="html"></span>',
  });
  app.mount('#app');
})();
