/* SIGMA 画面ビュー */
(function () {
  const { reactive, computed, watch, onMounted, ref } = Vue;
  const A = window.SigmaApp;
  const ItemEditor = window.SigmaComponents.ItemEditor;

  // ---- ログイン ----
  const LoginView = {
    template: `
      <div class="login-wrap">
        <div class="login-card">
          <h1 class="login-logo">Σ</h1>
          <h2>SIGMA</h2>
          <p class="muted">System for Integrated Governance &amp; Management Architecture</p>
          <form @submit.prevent="submit">
            <input v-model="username" placeholder="ユーザー名" autocomplete="username" required>
            <input v-model="password" type="password" placeholder="パスワード" autocomplete="current-password" required>
            <button type="submit" class="btn primary block" :disabled="loading">{{ loading ? 'ログイン中…' : 'ログイン' }}</button>
          </form>
          <div v-if="error" class="error-msg">{{ error }}</div>
        </div>
      </div>
    `,
    setup() {
      const username = ref('');
      const password = ref('');
      const loading = ref(false);
      const error = ref('');
      async function submit() {
        loading.value = true;
        error.value = '';
        try {
          const data = await SigmaApi.post('/auth/login', { username: username.value, password: password.value });
          SigmaApi.csrfToken = data.csrf_token;
          A.state.authenticated = true;
          A.state.user = data.user;
          A.navigate('/');
        } catch (e) {
          error.value = e.message;
        } finally {
          loading.value = false;
        }
      }
      return { username, password, loading, error, submit };
    },
  };

  // ---- ダッシュボード ----
  const DashboardView = {
    template: `
      <div class="view">
        <h2>ダッシュボード <span class="muted date-label">{{ data ? data.today : '' }}</span></h2>
        <form class="quick-capture" @submit.prevent="capture">
          <input v-model="captureText" placeholder="クイックキャプチャ: 思いついたことを即メモ（EnterでInboxへ）">
          <button type="submit" class="btn primary">＋</button>
        </form>
        <div v-if="!data" class="loading">読み込み中…</div>
        <div v-else class="dash-grid">
          <section class="card">
            <h3><s-icon name="calendar" :size="15"></s-icon> 今日の予定</h3>
            <ul class="item-list">
              <li v-for="ev in data.events" :key="ev.id" @click="openItem(ev)" class="clickable">
                <span class="time">{{ fmtTime(ev.start_at) }}</span> {{ ev.title || '(無題)' }}
              </li>
              <li v-if="!data.events.length" class="muted">予定はありません</li>
            </ul>
          </section>
          <section class="card">
            <h3><s-icon name="check-square" :size="15"></s-icon> 期限の近いタスク</h3>
            <ul class="item-list">
              <li v-for="t in data.tasks_due" :key="t.id" class="task-row">
                <button type="button" class="check-btn" @click.stop="completeTask(t)"><s-icon name="circle" :size="17"></s-icon></button>
                <span @click="openItem(t)" class="clickable grow" :class="{overdue: isOverdue(t)}">
                  {{ t.title || '(無題)' }} <span class="muted small">{{ fmtDateTime(t.due_at) }}</span>
                </span>
              </li>
              <li v-if="!data.tasks_due.length" class="muted">該当タスクはありません</li>
            </ul>
          </section>
          <section class="card">
            <h3><s-icon name="repeat" :size="15"></s-icon> 今日の習慣</h3>
            <ul class="item-list">
              <li v-for="h in data.habits" :key="h.id" class="habit-row">
                <button type="button" class="habit-check" :class="{done: isHabitDone(h)}" @click.stop="toggleHabit(h)">
                  <s-icon :name="isHabitDone(h) ? 'check-circle' : 'circle'" :size="17"></s-icon>
                </button>
                <span @click="openItem(h)" class="clickable grow">{{ h.title }}</span>
                <span class="muted small">{{ h.today_log ? h.today_log.value : 0 }}/{{ h.target_value }}</span>
              </li>
              <li v-if="!data.habits.length" class="muted">今日の習慣はありません</li>
            </ul>
          </section>
          <section class="card">
            <h3><s-icon name="inbox" :size="15"></s-icon> Inbox <span class="badge">{{ data.inbox_count }}</span></h3>
            <p class="muted">未整理のアイテムがあります</p>
            <button type="button" class="btn small" @click="navigate('/inbox')">整理する</button>
          </section>
          <section class="card">
            <h3><s-icon name="pin" :size="15"></s-icon> ピン留め</h3>
            <ul class="item-list">
              <li v-for="p in data.pinned" :key="p.id" @click="openItem(p)" class="clickable">
                <s-icon :name="typeIcon(p.type)" :size="13"></s-icon> {{ p.title || '(無題)' }}
              </li>
              <li v-if="!data.pinned.length" class="muted">ピン留めはありません</li>
            </ul>
          </section>
          <section class="card">
            <h3><s-icon name="clock" :size="15"></s-icon> 最近の更新</h3>
            <ul class="item-list">
              <li v-for="r in data.recent" :key="r.id" @click="openItem(r)" class="clickable">
                <s-icon :name="typeIcon(r.type)" :size="13"></s-icon> {{ r.title || '(無題)' }} <span class="muted small">{{ fmtDateTime(r.updated_at) }}</span>
              </li>
            </ul>
          </section>
        </div>
      </div>
    `,
    setup() {
      const data = ref(null);
      const captureText = ref('');
      async function load() {
        try {
          data.value = await SigmaApi.get('/dashboard');
        } catch (e) { /* 認証切れ等 */ }
      }
      async function capture() {
        const text = captureText.value.trim();
        if (!text) return;
        try {
          await SigmaApi.post('/items', { type: 'inbox', title: text.slice(0, 100), body: text });
          captureText.value = '';
          load();
        } catch (e) {
          alert(e.message);
        }
      }
      function isOverdue(t) {
        return t.due_at && new Date(t.due_at) < new Date();
      }
      function isHabitDone(h) {
        return h.today_log && h.today_log.value >= (h.target_value || 1);
      }
      async function toggleHabit(h) {
        try {
          if (isHabitDone(h)) {
            await SigmaApi.del('/habits/' + h.id + '/logs/' + data.value.today);
          } else {
            await SigmaApi.post('/habits/' + h.id + '/logs', { date: data.value.today, value: h.target_value || 1 });
          }
          load();
        } catch (e) {
          alert(e.message);
        }
      }
      async function completeTask(t) {
        try {
          await SigmaApi.patch('/items/' + t.id, { status: 'done' });
          load();
        } catch (e) {
          alert(e.message);
        }
      }
      onMounted(load);
      return {
        data, captureText, capture, isOverdue, isHabitDone, toggleHabit, completeTask,
        openItem: A.navigateToItem, navigate: A.navigate,
        fmtTime: A.fmtTime, fmtDateTime: A.fmtDateTime, typeIcon: A.typeIcon,
      };
    },
  };

  // ---- Inbox ----
  const InboxView = {
    components: { 'item-editor': ItemEditor },
    template: `
      <div class="view">
        <h2><s-icon name="inbox" :size="19"></s-icon> Inbox <span class="badge">{{ items.length }}</span></h2>
        <div class="split">
          <div class="list-pane">
            <form class="quick-capture" @submit.prevent="capture">
              <input v-model="captureText" placeholder="クイックキャプチャ">
              <button type="submit" class="btn primary">＋</button>
            </form>
            <ul class="item-list">
              <li v-for="item in items" :key="item.id" @click="select(item)" :class="{active: selectedId===item.id}" class="clickable">
                {{ item.title || '(無題)' }}
                <span class="muted small">{{ fmtDateTime(item.created_at) }}</span>
              </li>
              <li v-if="!items.length" class="muted"><s-icon name="check-circle" :size="14"></s-icon> Inbox は空です</li>
            </ul>
          </div>
          <div class="editor-pane" v-if="selectedId">
            <p class="muted small">種別を選んで保存すると整理できます</p>
            <item-editor :item-id="selectedId" @saved="onSaved" @deleted="onDeleted"></item-editor>
          </div>
        </div>
      </div>
    `,
    setup() {
      const items = ref([]);
      const selectedId = ref(null);
      const captureText = ref('');
      async function load() {
        const data = await SigmaApi.get('/items?type=inbox&sort=created_at&order=desc');
        items.value = data.items || [];
      }
      async function capture() {
        const text = captureText.value.trim();
        if (!text) return;
        await SigmaApi.post('/items', { type: 'inbox', title: text.slice(0, 100), body: text });
        captureText.value = '';
        load();
      }
      function select(item) { selectedId.value = item.id; }
      function onSaved() { load(); }
      function onDeleted(id) {
        if (selectedId.value === id) selectedId.value = null;
        load();
      }
      watch(() => A.state.route.params.id, (id) => { if (id) selectedId.value = id; }, { immediate: true });
      onMounted(load);
      return { items, selectedId, captureText, capture, select, onSaved, onDeleted, fmtDateTime: A.fmtDateTime };
    },
  };

  // ---- 一覧ビュー共通ロジックを持つファクトリ ----
  function makeListView(config) {
    return {
      components: { 'item-editor': ItemEditor },
      template: `
        <div class="view">
          <div class="view-header">
            <h2><s-icon :name="icon" :size="19"></s-icon> {{ title }} <span class="badge">{{ items.length }}</span></h2>
            <button type="button" class="btn primary" @click="createNew">＋ 新規</button>
          </div>
          <div class="search-row" v-if="searchable">
            <input v-model="q" @input="load" placeholder="絞り込み検索">
          </div>
          <div class="split">
            <div class="list-pane">
              <ul class="item-list">
                <li v-for="item in items" :key="item.id" @click="select(item)" :class="{active: selectedId===item.id}" class="clickable">
                  <span v-if="item.pinned"><s-icon name="pin" :size="13"></s-icon></span> {{ item.title || '(無題)' }}
                  <div class="item-sub">
                    <span v-for="t in item.tags" :key="t.name" class="tag-mini">{{ t.name }}</span>
                    <span class="muted small">{{ subLabel(item) }}</span>
                  </div>
                </li>
                <li v-if="!items.length" class="muted">アイテムがありません</li>
              </ul>
            </div>
            <div class="editor-pane" v-if="editorKey">
              <item-editor :key="editorKey" :item-id="selectedId" :type="type" @saved="onSaved" @deleted="onDeleted"></item-editor>
            </div>
          </div>
        </div>
      `,
      setup() {
        const items = ref([]);
        const selectedId = ref(null);
        const editorKey = ref(0);
        const q = ref('');
        async function load() {
          let path = '/items?type=' + config.type + '&sort=' + (config.sort || 'updated_at') + '&limit=100';
          if (q.value.trim()) path += '&q=' + encodeURIComponent(q.value.trim());
          try {
            const data = await SigmaApi.get(path);
            items.value = data.items || [];
          } catch (e) { /* ignore */ }
        }
        function select(item) {
          selectedId.value = item.id;
          editorKey.value++;
          A.navigate(config.route + '/' + item.id);
        }
        function createNew() {
          selectedId.value = null;
          editorKey.value++;
          A.navigate(config.route + '/new');
        }
        function onSaved(item) {
          load();
          if (!selectedId.value) {
            selectedId.value = item.id;
            A.navigate(config.route + '/' + item.id);
          }
        }
        function onDeleted(id) {
          if (selectedId.value === id) selectedId.value = null;
          editorKey.value = 0;
          A.navigate(config.route);
          load();
        }
        function subLabel(item) {
          if (config.type === 'bookmark') return item.url || '';
          return A.fmtDateTime(item.updated_at);
        }
        watch(() => A.state.route.params.id, (id) => {
          if (id && id !== 'new') { selectedId.value = id; editorKey.value++; }
          else if (id === 'new') { selectedId.value = null; editorKey.value++; }
        }, { immediate: true });
        onMounted(load);
        return {
          items, selectedId, editorKey, q, load, select, createNew, onSaved, onDeleted, subLabel,
          title: config.title, icon: config.icon, type: config.type,
          searchable: config.searchable !== false,
        };
      },
    };
  }

  const NotesView = makeListView({ type: 'note', title: 'メモ・ナレッジ', icon: 'file-text', route: '/notes' });
  const ContactsView = makeListView({ type: 'contact', title: '連絡先', icon: 'user', route: '/contacts', sort: 'title' });
  const BookmarksView = makeListView({ type: 'bookmark', title: 'ブックマーク', icon: 'bookmark', route: '/bookmarks' });

  // ---- 日記 ----
  const JournalView = {
    components: { 'item-editor': ItemEditor, 'md-editor': window.SigmaComponents.MdEditor },
    template: `
      <div class="view">
        <div class="view-header">
          <h2><s-icon name="book-open" :size="19"></s-icon> 日記</h2>
          <input type="date" v-model="date" @change="load" class="date-input">
        </div>
        <div class="split">
          <div class="list-pane calendar-pane">
            <div class="cal-nav">
              <button type="button" class="btn small" @click="shiftMonth(-1)">‹</button>
              <strong>{{ calYear }}/{{ calMonth }}</strong>
              <button type="button" class="btn small" @click="shiftMonth(1)">›</button>
            </div>
            <div class="cal-grid">
              <span v-for="w in ['月','火','水','木','金','土','日']" :key="w" class="cal-week">{{ w }}</span>
              <span v-for="cell in calCells" :key="cell.key" class="cal-cell"
                :class="{other: !cell.inMonth, today: cell.date===today, selected: cell.date===date, hasentry: cell.hasEntry}"
                @click="pickDate(cell)">{{ cell.day }}</span>
            </div>
          </div>
          <div class="editor-pane">
            <div v-if="itemId">
              <item-editor :key="itemId" :item-id="itemId" @saved="onSaved" @deleted="onDeleted"></item-editor>
            </div>
            <div v-else class="journal-new">
              <h3>{{ date }} の日記</h3>
              <md-editor v-model="draftBody"></md-editor>
              <button type="button" class="btn primary" @click="createJournal" :disabled="saving">{{ saving ? '保存中…' : 'この日の日記を作成' }}</button>
            </div>
          </div>
        </div>
      </div>
    `,
    setup() {
      const date = ref(A.todayStr());
      const itemId = ref(null);
      const draftBody = ref('');
      const saving = ref(false);
      const entriesDates = ref({});
      const calYear = ref(0);
      const calMonth = ref(0);

      async function load() {
        try {
          const data = await SigmaApi.get('/journals/' + date.value);
          if (data.exists && data.item) {
            itemId.value = data.item.id;
          } else {
            itemId.value = null;
            draftBody.value = '';
          }
        } catch (e) {
          itemId.value = null;
        }
        loadCalendar();
      }

      async function loadCalendar() {
        const [y, m] = date.value.split('-').map(Number);
        calYear.value = y;
        calMonth.value = m;
        try {
          const data = await SigmaApi.get('/items?type=journal&limit=200&sort=journal_date');
          const map = {};
          (data.items || []).forEach(j => { if (j.journal_date) map[j.journal_date] = true; });
          entriesDates.value = map;
        } catch (e) { /* ignore */ }
      }

      const calCells = computed(() => {
        const y = calYear.value, m = calMonth.value;
        if (!y) return [];
        const first = new Date(y, m - 1, 1);
        let startDow = first.getDay() - 1;
        if (startDow < 0) startDow = 6;
        const daysInMonth = new Date(y, m, 0).getDate();
        const cells = [];
        const prevDays = new Date(y, m - 1, 0).getDate();
        for (let i = startDow - 1; i >= 0; i--) {
          const d = new Date(y, m - 2, prevDays - i);
          cells.push(cellObj(d, false));
        }
        for (let d = 1; d <= daysInMonth; d++) {
          cells.push(cellObj(new Date(y, m - 1, d), true));
        }
        const remainder = cells.length % 7;
        if (remainder) {
          for (let d = 1; d <= 7 - remainder; d++) {
            cells.push(cellObj(new Date(y, m, d), false));
          }
        }
        return cells;
      });

      function cellObj(d, inMonth) {
        const ds = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        return { key: ds, day: d.getDate(), date: ds, inMonth, hasEntry: !!entriesDates.value[ds] };
      }

      function pickDate(cell) {
        date.value = cell.date;
        A.navigate('/journal/' + cell.date);
        load();
      }
      function shiftMonth(delta) {
        const [y, m] = date.value.split('-').map(Number);
        const d = new Date(y, m - 1 + delta, 1);
        const nd = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-01';
        date.value = nd;
        load();
      }
      async function createJournal() {
        saving.value = true;
        try {
          const data = await SigmaApi.put('/journals/' + date.value, { body: draftBody.value });
          itemId.value = data.item.id;
          loadCalendar();
        } catch (e) {
          alert(e.message);
        } finally {
          saving.value = false;
        }
      }
      function onSaved() { loadCalendar(); }
      function onDeleted() { itemId.value = null; load(); }

      watch(() => A.state.route.params.date, (d) => {
        if (d && /^\d{4}-\d{2}-\d{2}$/.test(d)) {
          date.value = d;
          load();
        }
      }, { immediate: true });
      onMounted(load);

      return {
        date, itemId, draftBody, saving, calYear, calMonth, calCells,
        load, pickDate, shiftMonth, createJournal, onSaved, onDeleted,
        today: A.todayStr(),
      };
    },
  };

  // ---- タスク ----
  const TasksView = {
    components: { 'item-editor': ItemEditor },
    template: `
      <div class="view">
        <div class="view-header">
          <h2><s-icon name="check-square" :size="19"></s-icon> タスク</h2>
          <button type="button" class="btn primary" @click="createNew">＋ 新規</button>
        </div>
        <div class="filter-tabs">
          <button v-for="f in filters" :key="f.key" type="button" :class="{active: filter===f.key}" @click="filter=f.key; load()">{{ f.label }}</button>
        </div>
        <div class="split">
          <div class="list-pane">
            <ul class="item-list">
              <li v-for="t in items" :key="t.id" class="task-row" :class="{active: selectedId===t.id}">
                <button type="button" class="check-btn" :class="{done: t.status==='done'}" @click.stop="toggleDone(t)">
                  {{ t.status==='done' ? '●' : '○' }}
                </button>
                <span @click="select(t)" class="clickable grow" :class="{strike: t.status==='done'}">
                  {{ t.title || '(無題)' }}
                  <span v-if="t.priority>=3" class="prio high">高</span>
                  <span v-else-if="t.priority===2" class="prio mid">中</span>
                  <div class="item-sub">
                    <span v-if="t.due_at" class="muted small" :class="{overdue: isOverdue(t)}">期限 {{ fmtDateTime(t.due_at) }}</span>
                    <span v-for="tag in t.tags" :key="tag.name" class="tag-mini">{{ tag.name }}</span>
                  </div>
                </span>
              </li>
              <li v-if="!items.length" class="muted">タスクがありません</li>
            </ul>
          </div>
          <div class="editor-pane" v-if="editorKey">
            <item-editor :key="editorKey" :item-id="selectedId" type="task" @saved="onSaved" @deleted="onDeleted"></item-editor>
          </div>
        </div>
      </div>
    `,
    setup() {
      const items = ref([]);
      const selectedId = ref(null);
      const editorKey = ref(0);
      const filter = ref('active');
      const filters = [
        { key: 'active', label: '未完了' },
        { key: 'today', label: '今日まで' },
        { key: 'done', label: '完了済み' },
        { key: 'all', label: 'すべて' },
      ];
      async function load() {
        let path = '/items?type=task&limit=100&sort=due_at&order=asc';
        if (filter.value === 'active') path += '&status=todo';
        if (filter.value === 'done') path += '&status=done';
        try {
          const data = await SigmaApi.get(path);
          let list = data.items || [];
          if (filter.value === 'active') {
            const doing = await SigmaApi.get('/items?type=task&status=doing&limit=100&sort=due_at&order=asc');
            list = [...(doing.items || []), ...list];
          }
          items.value = list;
        } catch (e) { /* ignore */ }
      }
      function select(t) {
        selectedId.value = t.id;
        editorKey.value++;
        A.navigate('/tasks/' + t.id);
      }
      function createNew() {
        selectedId.value = null;
        editorKey.value++;
        A.navigate('/tasks/new');
      }
      async function toggleDone(t) {
        try {
          await SigmaApi.patch('/items/' + t.id, { status: t.status === 'done' ? 'todo' : 'done' });
          load();
        } catch (e) {
          alert(e.message);
        }
      }
      function isOverdue(t) {
        return t.status !== 'done' && t.due_at && new Date(t.due_at) < new Date();
      }
      function onSaved(item) {
        load();
        if (!selectedId.value) {
          selectedId.value = item.id;
          A.navigate('/tasks/' + item.id);
        }
      }
      function onDeleted() {
        selectedId.value = null;
        editorKey.value = 0;
        A.navigate('/tasks');
        load();
      }
      watch(() => A.state.route.params.id, (id) => {
        if (id && id !== 'new') { selectedId.value = id; editorKey.value++; }
        else if (id === 'new') { selectedId.value = null; editorKey.value++; }
      }, { immediate: true });
      onMounted(load);
      return {
        items, selectedId, editorKey, filter, filters, select, createNew, toggleDone,
        isOverdue, onSaved, onDeleted, fmtDateTime: A.fmtDateTime,
      };
    },
  };

  // ---- カレンダー（予定） ----
  const CalendarView = {
    components: { 'item-editor': ItemEditor },
    template: `
      <div class="view">
        <div class="view-header">
          <h2><s-icon name="calendar" :size="19"></s-icon> カレンダー</h2>
          <button type="button" class="btn primary" @click="createNew">＋ 予定を追加</button>
        </div>
        <div class="split">
          <div class="list-pane calendar-pane wide">
            <div class="cal-nav">
              <button type="button" class="btn small" @click="shiftMonth(-1)">‹</button>
              <strong>{{ year }}/{{ month }}</strong>
              <button type="button" class="btn small" @click="shiftMonth(1)">›</button>
            </div>
            <div class="cal-grid events">
              <span v-for="w in ['月','火','水','木','金','土','日']" :key="w" class="cal-week">{{ w }}</span>
              <div v-for="cell in cells" :key="cell.key" class="cal-cell evt" :class="{other: !cell.inMonth, today: cell.date===today}">
                <span class="cal-day">{{ cell.day }}</span>
                <div v-for="ev in cell.events" :key="ev.id" class="cal-event" @click="select(ev)">
                  {{ ev.allDay ? '' : fmtTime(ev.start_at) + ' ' }}{{ ev.title || '(無題)' }}
                </div>
              </div>
            </div>
          </div>
          <div class="editor-pane" v-if="editorKey">
            <item-editor :key="editorKey" :item-id="selectedId" type="event" @saved="onSaved" @deleted="onDeleted"></item-editor>
          </div>
        </div>
      </div>
    `,
    setup() {
      const now = new Date();
      const year = ref(now.getFullYear());
      const month = ref(now.getMonth() + 1);
      const events = ref([]);
      const selectedId = ref(null);
      const editorKey = ref(0);

      async function load() {
        try {
          const data = await SigmaApi.get('/items?type=event&limit=200&sort=start_at&order=asc');
          events.value = (data.items || []).map(ev => {
            ev.allDay = ev.start_at && ev.start_at.endsWith('T00:00:00Z') && !ev.end_at;
            return ev;
          });
        } catch (e) { /* ignore */ }
      }

      const cells = computed(() => {
        const y = year.value, m = month.value;
        const first = new Date(y, m - 1, 1);
        let startDow = first.getDay() - 1;
        if (startDow < 0) startDow = 6;
        const daysInMonth = new Date(y, m, 0).getDate();
        const cells = [];
        const prevDays = new Date(y, m - 1, 0).getDate();
        for (let i = startDow - 1; i >= 0; i--) {
          cells.push(cellObj(new Date(y, m - 2, prevDays - i), false));
        }
        for (let d = 1; d <= daysInMonth; d++) {
          cells.push(cellObj(new Date(y, m - 1, d), true));
        }
        const remainder = cells.length % 7;
        if (remainder) {
          for (let d = 1; d <= 7 - remainder; d++) {
            cells.push(cellObj(new Date(y, m, d), false));
          }
        }
        return cells;
      });

      function cellObj(d, inMonth) {
        const ds = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        const dayEvents = events.value.filter(ev => {
          if (!ev.start_at) return false;
          const start = new Date(ev.start_at);
          const end = ev.end_at ? new Date(ev.end_at) : start;
          const dayStart = new Date(d.getFullYear(), d.getMonth(), d.getDate());
          const dayEnd = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59);
          return start <= dayEnd && end >= dayStart;
        });
        return { key: ds, day: d.getDate(), date: ds, inMonth, events: dayEvents };
      }

      function shiftMonth(delta) {
        const d = new Date(year.value, month.value - 1 + delta, 1);
        year.value = d.getFullYear();
        month.value = d.getMonth() + 1;
      }
      function select(ev) {
        selectedId.value = ev.id;
        editorKey.value++;
        A.navigate('/calendar/' + ev.id);
      }
      function createNew() {
        selectedId.value = null;
        editorKey.value++;
        A.navigate('/calendar/new');
      }
      function onSaved(item) {
        load();
        if (!selectedId.value) {
          selectedId.value = item.id;
          A.navigate('/calendar/' + item.id);
        }
      }
      function onDeleted() {
        selectedId.value = null;
        editorKey.value = 0;
        A.navigate('/calendar');
        load();
      }
      watch(() => A.state.route.params.id, (id) => {
        if (id && id !== 'new') { selectedId.value = id; editorKey.value++; }
        else if (id === 'new') { selectedId.value = null; editorKey.value++; }
      }, { immediate: true });
      onMounted(load);
      return {
        year, month, cells, selectedId, editorKey, shiftMonth, select, createNew, onSaved, onDeleted,
        today: A.todayStr(), fmtTime: A.fmtTime,
      };
    },
  };

  // ---- 習慣 ----
  const HabitsView = {
    components: { 'item-editor': ItemEditor },
    template: `
      <div class="view">
        <div class="view-header">
          <h2><s-icon name="repeat" :size="19"></s-icon> 習慣</h2>
          <button type="button" class="btn primary" @click="createNew">＋ 新規</button>
        </div>
        <div class="split">
          <div class="list-pane">
            <ul class="item-list">
              <li v-for="h in items" :key="h.id" class="habit-row" :class="{active: selectedId===h.id}">
                <button type="button" class="habit-check" :class="{done: h.doneToday}" @click.stop="toggle(h)">
                  <s-icon :name="h.doneToday ? 'check-circle' : 'circle'" :size="17"></s-icon>
                </button>
                <span @click="select(h)" class="clickable grow">
                  {{ h.title }}
                  <div class="item-sub">
                    <span class="streak" v-if="h.stats && h.stats.streak > 0"><s-icon name="flame" :size="13"></s-icon> {{ h.stats.streak }}日連続</span>
                    <span class="muted small" v-if="h.stats && h.stats.rate_30d !== null">30日達成率 {{ h.stats.rate_30d }}%</span>
                  </div>
                </span>
              </li>
              <li v-if="!items.length" class="muted">習慣が登録されていません</li>
            </ul>
          </div>
          <div class="editor-pane" v-if="editorKey">
            <item-editor :key="editorKey" :item-id="selectedId" type="habit" @saved="onSaved" @deleted="onDeleted"></item-editor>
          </div>
        </div>
      </div>
    `,
    setup() {
      const items = ref([]);
      const selectedId = ref(null);
      const editorKey = ref(0);
      async function load() {
        try {
          const data = await SigmaApi.get('/items?type=habit&limit=100&sort=title');
          const list = data.items || [];
          await Promise.all(list.map(async (h) => {
            try {
              h.stats = await SigmaApi.get('/habits/' + h.id + '/stats');
              h.doneToday = !!(h.stats.today && h.stats.today.value >= (h.stats.target_value || 1));
            } catch (e) {
              h.stats = null;
            }
          }));
          items.value = list;
        } catch (e) { /* ignore */ }
      }
      function select(h) {
        selectedId.value = h.id;
        editorKey.value++;
        A.navigate('/habits/' + h.id);
      }
      function createNew() {
        selectedId.value = null;
        editorKey.value++;
        A.navigate('/habits/new');
      }
      async function toggle(h) {
        const today = A.todayStr();
        try {
          if (h.doneToday) {
            await SigmaApi.del('/habits/' + h.id + '/logs/' + today);
          } else {
            await SigmaApi.post('/habits/' + h.id + '/logs', { date: today, value: (h.stats && h.stats.target_value) || 1 });
          }
          load();
        } catch (e) {
          alert(e.message);
        }
      }
      function onSaved(item) {
        load();
        if (!selectedId.value) {
          selectedId.value = item.id;
          A.navigate('/habits/' + item.id);
        }
      }
      function onDeleted() {
        selectedId.value = null;
        editorKey.value = 0;
        A.navigate('/habits');
        load();
      }
      watch(() => A.state.route.params.id, (id) => {
        if (id && id !== 'new') { selectedId.value = id; editorKey.value++; }
        else if (id === 'new') { selectedId.value = null; editorKey.value++; }
      }, { immediate: true });
      onMounted(load);
      return { items, selectedId, editorKey, select, createNew, toggle, onSaved, onDeleted };
    },
  };

  // ---- ファイル ----
  const FilesView = {
    template: `
      <div class="view">
        <div class="view-header">
          <h2><s-icon name="paperclip" :size="19"></s-icon> ファイル</h2>
          <label class="btn primary file-btn">アップロード
            <input type="file" hidden @change="upload">
          </label>
        </div>
        <div class="search-row">
          <input v-model="q" @input="load" placeholder="ファイル名で検索">
        </div>
        <div v-if="uploading" class="muted">アップロード中…</div>
        <div class="file-grid">
          <div v-for="f in items" :key="f.id" class="file-card">
            <img v-if="f.mime_type.startsWith('image/')" :src="attUrl(f.id)" class="file-thumb" @click="window.open(attUrl(f.id),'_blank')">
            <div v-else class="file-icon"><s-icon name="file" :size="40"></s-icon></div>
            <div class="file-name" :title="f.original_name">{{ f.original_name }}</div>
            <div class="muted small">{{ fmtSize(f.size_bytes) }} ・ {{ fmtDateTime(f.created_at) }}</div>
            <div class="muted small" v-if="f.items && f.items.length">
              リンク: <a v-for="it in f.items" :key="it.id" href="#" @click.prevent="goItem(it)" class="file-link">{{ it.title || '(無題)' }}</a>
            </div>
            <div class="file-actions">
              <a :href="attUrl(f.id, true)" class="btn small">DL</a>
              <button type="button" class="btn small danger" @click="remove(f)">削除</button>
            </div>
          </div>
          <div v-if="!items.length" class="muted">ファイルがありません</div>
        </div>
      </div>
    `,
    setup() {
      const items = ref([]);
      const q = ref('');
      const uploading = ref(false);
      async function load() {
        try {
          const data = await SigmaApi.get('/attachments' + (q.value.trim() ? '?q=' + encodeURIComponent(q.value.trim()) : ''));
          items.value = data.items || [];
        } catch (e) { /* ignore */ }
      }
      async function upload(event) {
        const file = event.target.files && event.target.files[0];
        if (!file) return;
        uploading.value = true;
        try {
          await SigmaApi.upload(file);
          load();
        } catch (e) {
          alert('アップロード失敗: ' + e.message);
        } finally {
          uploading.value = false;
          event.target.value = '';
        }
      }
      function attUrl(id, dl) { return SigmaApi.attachmentUrl(id, dl); }
      function fmtSize(bytes) {
        if (bytes < 1024) return bytes + 'B';
        if (bytes < 1048576) return Math.round(bytes / 1024) + 'KB';
        return (bytes / 1048576).toFixed(1) + 'MB';
      }
      async function remove(f) {
        if (!confirm('「' + f.original_name + '」を削除しますか？')) return;
        try {
          await SigmaApi.del('/attachments/' + f.id);
          load();
        } catch (e) {
          alert(e.message);
        }
      }
      function goItem(it) { A.navigateToItem(it); }
      onMounted(load);
      return { items, q, uploading, load, upload, attUrl, fmtSize, remove, goItem, fmtDateTime: A.fmtDateTime, window };
    },
  };

  // ---- 検索 ----
  const SearchView = {
    template: `
      <div class="view">
        <h2><s-icon name="search" :size="19"></s-icon> 検索</h2>
        <div class="search-row">
          <input v-model="q" @keydown.enter="search" placeholder="全文検索（日本語OK）" class="search-input">
          <button type="button" class="btn primary" @click="search">検索</button>
        </div>
        <ul class="item-list" v-if="searched">
          <li v-for="item in results" :key="item.id" @click="openItem(item)" class="clickable">
            <s-icon :name="typeIcon(item.type)" :size="13"></s-icon> <strong>{{ item.title || '(無題)' }}</strong>
            <div class="muted small">{{ item.snippet }}</div>
          </li>
          <li v-if="!results.length" class="muted">見つかりませんでした</li>
        </ul>
      </div>
    `,
    setup() {
      const q = ref('');
      const results = ref([]);
      const searched = ref(false);
      async function search() {
        if (!q.value.trim()) return;
        try {
          const data = await SigmaApi.get('/search?q=' + encodeURIComponent(q.value.trim()));
          results.value = data.items || [];
          searched.value = true;
        } catch (e) {
          alert(e.message);
        }
      }
      watch(() => A.state.route.params.q, (param) => {
        if (param) {
          q.value = param;
          search();
        }
      }, { immediate: true });
      return { q, results, searched, search, openItem: A.navigateToItem, typeIcon: A.typeIcon };
    },
  };

  // ---- 設定 ----
  const SettingsView = {
    template: `
      <div class="view settings">
        <h2><s-icon name="settings" :size="19"></s-icon> 設定</h2>

        <section class="card">
          <h3>パスワード変更</h3>
          <form @submit.prevent="changePassword" class="settings-form">
            <input v-model="pwCurrent" type="password" placeholder="現在のパスワード" autocomplete="current-password">
            <input v-model="pwNew" type="password" placeholder="新しいパスワード（8文字以上）" autocomplete="new-password">
            <button type="submit" class="btn">変更</button>
          </form>
          <div v-if="pwMsg" class="info-msg">{{ pwMsg }}</div>
        </section>

        <section class="card">
          <h3>APIキー（AI-Memory 連携用）</h3>
          <p class="muted small">外部システムから REST API を呼び出すためのキーです。平文は発行時に一度だけ表示されます。</p>
          <form @submit.prevent="createKey" class="settings-form inline">
            <input v-model="keyName" placeholder="キー名（例: ai-memory）">
            <select v-model="keyScopes">
              <option value="read,write,sync">read+write+sync</option>
              <option value="read">read のみ</option>
              <option value="read,sync">read+sync</option>
            </select>
            <button type="submit" class="btn">発行</button>
          </form>
          <div v-if="newKeyToken" class="key-token-box">
            <p class="warn"><s-icon name="alert-triangle" :size="14"></s-icon> このキーは今だけ表示されます。安全な場所にコピーしてください:</p>
            <code class="key-token">{{ newKeyToken }}</code>
            <button type="button" class="btn small" @click="copyToken">コピー</button>
          </div>
          <ul class="item-list">
            <li v-for="k in keys" :key="k.id">
              <strong>{{ k.name }}</strong> <code class="muted">{{ k.key_prefix }}</code>
              <span class="muted small">{{ k.scopes }}</span>
              <span v-if="k.revoked_at" class="muted small">（無効化済み）</span>
              <span v-else-if="k.last_used_at" class="muted small">最終使用 {{ fmtDateTime(k.last_used_at) }}</span>
              <button v-if="!k.revoked_at" type="button" class="btn small danger" @click="revokeKey(k)">無効化</button>
            </li>
            <li v-if="!keys.length" class="muted">APIキーはありません</li>
          </ul>
        </section>

        <section class="card">
          <h3><s-icon name="link" :size="15"></s-icon> MCP 接続ガイド（AI から SIGMA を操作）</h3>
          <p class="muted small">
            AI エージェントに SIGMA を読み書きさせる MCP サーバーの接続設定です。
            <strong>ChatGPT / Gemini / Claude / Muse は OAuth 方式</strong>（APIキー不要・ブラウザで許可）、
            <strong>Devin / CLI は Bearer キー方式</strong>（上のAPIキーを使用）で接続します。
          </p>
          <div class="mcp-url-row">
            <span class="muted small">MCP サーバーURL:</span>
            <code class="key-token">{{ mcpUrl }}</code>
            <button type="button" class="btn small" @click="copyText(mcpUrl)">コピー</button>
          </div>
          <div class="mcp-tabs">
            <button v-for="svc in mcpServices" :key="svc.id" type="button"
              class="mcp-tab" :class="{active: mcpTab === svc.id}" @click="mcpTab = svc.id">{{ svc.label }}</button>
          </div>
          <div v-for="svc in mcpServices" :key="'pane-'+svc.id" v-show="mcpTab === svc.id" class="mcp-pane">
            <ol class="mcp-steps">
              <li v-for="(step, i) in svc.steps" :key="i">
                <span v-html="step"></span>
              </li>
            </ol>
            <div v-if="svc.note" class="info-msg small" v-html="svc.note"></div>
            <div v-if="svc.config" class="copy-block">
              <pre>{{ svc.config() }}</pre>
              <button type="button" class="btn small" @click="copyText(svc.config())">コピー</button>
            </div>
          </div>
        </section>

        <section class="card">
          <h3>AI-Memory 連携</h3>
          <p class="muted small">
            連携基盤のエンドポイント: <code>GET /api/v1/ai/context</code>（現在のコンテキスト）、
            <code>GET /api/v1/sync/changes</code>（差分同期）、<code>POST /api/v1/sync/import</code>（記憶の取り込み）。
            各アイテムの <code>ai_sync_policy</code> を <code>exclude</code> にするとAI連携対象から除外されます。
          </p>
        </section>

        <section class="card">
          <h3>データのエクスポート</h3>
          <a :href="exportUrl" class="btn">JSON でエクスポート</a>
        </section>

        <section class="card">
          <h3>アカウント</h3>
          <p>{{ user ? user.display_name + '（' + user.username + '）' : '' }}</p>
          <button type="button" class="btn danger" @click="logout">ログアウト</button>
        </section>
      </div>
    `,
    setup() {
      const keys = ref([]);
      const keyName = ref('');
      const keyScopes = ref('read,write,sync');
      const newKeyToken = ref('');
      const pwCurrent = ref('');
      const pwNew = ref('');
      const pwMsg = ref('');
      const user = computed(() => A.state.user);

      const exportUrl = computed(() => SigmaApi.url('/export/json'));

      // ---- MCP 接続ガイド ----
      const mcpTab = ref('chatgpt');
      const mcpUrl = (typeof window.__SIGMA__ !== 'undefined')
        ? location.origin + window.__SIGMA__.apiBase + '/mcp'
        : location.origin + '/api/v1/mcp';
      const oauthBase = mcpUrl.replace(/\/api\/v1\/mcp$/, '');
      const KEY_HINT = 'sgm_（上で発行したAPIキー）';
      function stdioConfig() {
        return JSON.stringify({
          mcpServers: {
            sigma: {
              command: 'php',
              args: ['C:/xampp/htdocs/SIGMA/backend/bin/mcp-bridge.php'],
              env: { SIGMA_MCP_URL: mcpUrl, SIGMA_API_KEY: KEY_HINT },
            },
          },
        }, null, 2);
      }
      function devinConfig() {
        return JSON.stringify({
          mcpServers: {
            sigma: {
              type: 'http',
              url: mcpUrl,
              headers: { Authorization: 'Bearer ' + KEY_HINT },
            },
          },
        }, null, 2);
      }
      const mcpServices = [
        {
          id: 'chatgpt', label: 'ChatGPT',
          steps: [
            'ChatGPT の <b>設定 → プラグイン（アプリ）</b>を開き、<b>カスタム MCP サーバーを追加</b>を選びます（開発者モード・有料プランが必要な場合があります）。',
            '接続タイプは<b>サーバーURL</b>を選び、URL に上の <b>MCP サーバーURL</b> を貼り付けます。',
            '認証は <b>OAuth</b> を選びます。エンドポイント・クライアント登録はサーバーから<b>自動検出</b>されるため、詳細設定は空のままで問題ありません。',
            '作成時に SIGMA の許可画面がブラウザで開くので、<b>SIGMA のユーザー名とパスワード</b>を入力して許可します。',
          ],
          note: '手動で入力する場合の値: 認可URL <code>' + oauthBase + '/oauth/authorize</code> ／ トークンURL <code>' + oauthBase + '/oauth/token</code> ／ 登録URL <code>' + oauthBase + '/oauth/register</code>。クライアントID・シークレットは動的登録されるので不要です。',
        },
        {
          id: 'gemini', label: 'Gemini',
          steps: [
            '<b>gemini.google.com</b> を開き、<b>設定 → 接続済みアプリ（Connected Apps）</b>を開きます。',
            '<b>カスタムアプリ → カスタムアプリを追加</b>を選び、上の <b>MCP サーバーURL</b> を貼り付けます。',
            '次へ進むとサインイン画面（SIGMA の許可画面）が開くので、<b>SIGMA のユーザー名とパスワード</b>で許可します。',
            'チャットで <b>@</b> を入力し sigma を選んで使います。',
          ],
          note: '要件: 個人Googleアカウント・18歳以上・米国・アクティビティ保存オン・英語UI（Google側の制限）。Gemini CLI なら Bearer キーでも接続できます: <code>gemini mcp add --transport http --scope user --header "Authorization: Bearer キー" sigma ' + mcpUrl + '</code>',
        },
        {
          id: 'claude', label: 'Claude',
          steps: [
            '<b>claude.ai → Settings → Connectors</b>（またはデスクトップアプリのコネクタ設定）で <b>Add custom connector</b> を選びます。',
            'URL に上の <b>MCP サーバーURL</b> を入力し、OAuth でサインインします（SIGMA の許可画面が開きます）。',
            'デスクトップアプリで stdio 接続したい場合は、下の設定 JSON を <code>claude_desktop_config.json</code> に書きます（PHP が必要）。',
          ],
          note: 'stdio ブリッジ方式では Bearer キー（上のAPIキー欄で発行）が必要です。',
          config: stdioConfig,
        },
        {
          id: 'muse', label: 'Muse',
          steps: [
            'Muse の <b>Settings → Connectors</b> で <b>Add custom connector</b> を選び、上の <b>MCP サーバーURL</b> を貼り付けます。',
            '開いたサインイン画面（SIGMA の許可画面）で <b>SIGMA のユーザー名とパスワード</b>を入力して許可します。',
          ],
          note: 'Muse は Meta のクラウドから接続するため HTTPS の公開URLが必要です（本番環境で利用可）。チャットで「Create a Custom Connector for a new remote MCP server… URL: ' + mcpUrl + ' Auth: OAuth」と依頼しても追加できます。',
        },
        {
          id: 'devin', label: 'Devin',
          steps: [
            '<b>Customize → MCPs</b> タブで <b>+ → New MCP</b> を選びます。',
            'Transport は <b>HTTP</b>、Server URL に上の <b>MCP サーバーURL</b>、ヘッダに <code>Authorization: Bearer キー</code>（上のAPIキー欄で発行）を設定します。',
            'Devin CLI の場合は下の JSON を <code>mcp_config.json</code> に書くか、<code>devin mcp add sigma ' + mcpUrl + '</code> 後にヘッダを設定します。',
          ],
          note: '組織全体で使う場合は管理者が org スコープで Add custom MCP を行います。',
          config: devinConfig,
        },
      ];
      function copyText(t) {
        if (navigator.clipboard) {
          navigator.clipboard.writeText(t);
        }
      }

      async function loadKeys() {
        try {
          const data = await SigmaApi.get('/api-keys');
          keys.value = data.items || [];
        } catch (e) { /* ignore */ }
      }
      async function createKey() {
        if (!keyName.value.trim()) return;
        try {
          const data = await SigmaApi.post('/api-keys', { name: keyName.value.trim(), scopes: keyScopes.value });
          newKeyToken.value = data.token;
          keyName.value = '';
          loadKeys();
        } catch (e) {
          alert(e.message);
        }
      }
      async function revokeKey(k) {
        if (!confirm('キー「' + k.name + '」を無効化しますか？')) return;
        try {
          await SigmaApi.del('/api-keys/' + k.id);
          loadKeys();
        } catch (e) {
          alert(e.message);
        }
      }
      function copyToken() {
        if (navigator.clipboard) {
          navigator.clipboard.writeText(newKeyToken.value);
        }
      }
      async function changePassword() {
        pwMsg.value = '';
        try {
          await SigmaApi.put('/auth/password', { current_password: pwCurrent.value, new_password: pwNew.value });
          pwMsg.value = 'パスワードを変更しました';
          pwCurrent.value = '';
          pwNew.value = '';
        } catch (e) {
          pwMsg.value = 'エラー: ' + e.message;
        }
      }
      async function logout() {
        try {
          await SigmaApi.post('/auth/logout');
        } catch (e) { /* ignore */ }
        A.state.authenticated = false;
        A.state.user = null;
      }
      onMounted(loadKeys);
      return {
        keys, keyName, keyScopes, newKeyToken, pwCurrent, pwNew, pwMsg, user,
        exportUrl, createKey, revokeKey, copyToken, changePassword, logout,
        mcpTab, mcpUrl, mcpServices, copyText,
        fmtDateTime: A.fmtDateTime,
      };
    },
  };

  window.SigmaViews = {
    LoginView, DashboardView, InboxView, NotesView, JournalView, TasksView,
    CalendarView, HabitsView, ContactsView, BookmarksView, FilesView, SearchView, SettingsView,
  };
})();
