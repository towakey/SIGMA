/* SIGMA 共通コンポーネント: Markdownエディタ / アイテムエディタ */
(function () {
  const { reactive, computed, watch, onMounted } = Vue;
  const A = window.SigmaApp;

  // ---- Markdown エディタ（編集/プレビュータブ） ----
  const MdEditor = {
    props: ['modelValue', 'minHeight'],
    emits: ['update:modelValue'],
    template: `
      <div class="md-editor">
        <div class="md-tabs">
          <button type="button" :class="{active: tab==='write'}" @click="tab='write'">編集</button>
          <button type="button" :class="{active: tab==='preview'}" @click="tab='preview'">プレビュー</button>
        </div>
        <textarea v-show="tab==='write'" :value="modelValue"
          @input="$emit('update:modelValue', $event.target.value)"
          :style="{minHeight: minHeight || '280px'}"
          placeholder="Markdown で記述できます。[[タイトル]] で他アイテムへのリンクになります。"
          class="md-textarea"></textarea>
        <div v-show="tab==='preview'" class="md-preview markdown-body" @click="onMdClick" v-html="preview"></div>
      </div>
    `,
    setup(props) {
      const tab = Vue.ref('write');
      const preview = computed(() => A.renderMarkdown(props.modelValue));
      return { tab, preview, onMdClick: A.onMarkdownClick };
    },
  };

  // ---- タグ入力 ----
  const TagInput = {
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: `
      <div class="tag-input">
        <span v-for="(t, i) in modelValue" :key="t" class="tag-chip">
          {{ t }}<button type="button" class="tag-remove" @click="remove(i)">×</button>
        </span>
        <input v-model="draft" @keydown.enter.prevent="add" @keydown.,.prevent="add"
          list="tag-suggestions" placeholder="タグを追加" class="tag-draft">
        <datalist id="tag-suggestions">
          <option v-for="t in allTags" :key="t.id" :value="t.name"></option>
        </datalist>
      </div>
    `,
    setup(props, { emit }) {
      const draft = Vue.ref('');
      const allTags = computed(() => A.state.tags);
      function add() {
        const name = draft.value.trim().replace(/,+$/, '');
        if (name && !(props.modelValue || []).includes(name)) {
          emit('update:modelValue', [...(props.modelValue || []), name]);
        }
        draft.value = '';
      }
      function remove(i) {
        const next = (props.modelValue || []).slice();
        next.splice(i, 1);
        emit('update:modelValue', next);
      }
      return { draft, allTags, add, remove };
    },
  };

  // ---- 統合アイテムエディタ ----
  const ItemEditor = {
    components: { 'md-editor': MdEditor, 'tag-input': TagInput },
    props: ['itemId', 'type', 'journalDate'],
    emits: ['saved', 'deleted', 'close'],
    template: `
    <div class="item-editor" v-if="form">
      <div class="editor-header">
        <span class="type-badge"><s-icon :name="typeIcon(form.type)" :size="13"></s-icon> {{ typeLabel(form.type) }}</span>
        <select v-model="form.type" class="type-select" title="種別を変換">
          <option value="inbox">Inbox</option>
          <option value="note">メモ</option>
          <option value="task">タスク</option>
          <option value="event">予定</option>
          <option value="habit">習慣</option>
          <option value="contact">連絡先</option>
          <option value="bookmark">ブックマーク</option>
        </select>
        <button type="button" class="icon-btn" :class="{active: form.pinned}" @click="form.pinned = form.pinned ? 0 : 1" title="ピン留め"><s-icon name="pin" :size="15"></s-icon></button>
        <span class="spacer"></span>
        <button type="button" class="btn primary" @click="save" :disabled="saving">{{ saving ? '保存中…' : '保存' }}</button>
      </div>

      <input v-model="form.title" class="title-input" placeholder="タイトル">

      <!-- タスク固有 -->
      <div v-if="form.type==='task'" class="field-grid">
        <label>ステータス
          <select v-model="form.status">
            <option value="todo">未着手</option>
            <option value="doing">進行中</option>
            <option value="done">完了</option>
            <option value="canceled">キャンセル</option>
          </select>
        </label>
        <label>優先度
          <select v-model.number="form.priority">
            <option :value="0">なし</option>
            <option :value="1">低</option>
            <option :value="2">中</option>
            <option :value="3">高</option>
          </select>
        </label>
        <label>期限 <input type="datetime-local" v-model="dueLocal"></label>
      </div>

      <!-- 予定固有 -->
      <div v-if="form.type==='event'" class="field-grid">
        <label>開始 <input type="datetime-local" v-model="startLocal"></label>
        <label>終了 <input type="datetime-local" v-model="endLocal"></label>
        <label>場所 <input type="text" v-model="metaField('location').value" placeholder="場所"></label>
      </div>

      <!-- 習慣固有 -->
      <div v-if="form.type==='habit'" class="field-grid">
        <label>頻度
          <select v-model="freqSel">
            <option value="daily">毎日</option>
            <option value="weekdays">平日</option>
            <option value="weekend">土日</option>
            <option value="days">曜日指定</option>
          </select>
        </label>
        <label v-if="freqSel==='days'">曜日（1=月〜7=日）
          <input type="text" v-model="targetDaysStr" placeholder="例: 1,3,5">
        </label>
        <label>目標回数 <input type="number" min="1" v-model.number="targetValue"></label>
        <label>単位 <input type="text" v-model="unit" placeholder="回 / 分 など"></label>
      </div>

      <!-- 連絡先固有 -->
      <div v-if="form.type==='contact'" class="field-grid">
        <label>ふりがな <input type="text" v-model="metaField('kana').value"></label>
        <label>所属・会社 <input type="text" v-model="metaField('organization').value"></label>
        <label>役職 <input type="text" v-model="metaField('role').value"></label>
        <label>誕生日 <input type="date" v-model="metaField('birthday').value"></label>
        <label>メール（カンマ区切り） <input type="text" v-model="emailsStr"></label>
        <label>電話（カンマ区切り） <input type="text" v-model="phonesStr"></label>
      </div>
      <div v-if="form.type==='contact'" class="field-grid one">
        <label>リンク（1行1件: ラベル URL）
          <textarea v-model="linksStr" rows="2" placeholder="X https://x.com/example"></textarea>
        </label>
      </div>

      <!-- ブックマーク固有 -->
      <div v-if="form.type==='bookmark'" class="bookmark-fields">
        <div class="bookmark-url-row">
          <input type="url" v-model="form.url" placeholder="https://…" class="url-input">
          <button type="button" class="btn" @click="fetchMeta" :disabled="fetchingMeta">{{ fetchingMeta ? '取得中…' : '情報取得' }}</button>
          <label class="read-toggle"><input type="checkbox" v-model="isRead"> 既読</label>
        </div>
      </div>

      <!-- URL（汎用） -->
      <div v-if="form.type==='note' || form.type==='inbox'" class="field-grid one">
        <label>関連URL <input type="url" v-model="form.url" placeholder="https://…（任意）"></label>
      </div>

      <md-editor v-model="form.body"></md-editor>

      <div class="editor-section">
        <h4>タグ</h4>
        <tag-input v-model="formTags"></tag-input>
      </div>

      <!-- リンク -->
      <div v-if="form.id" class="editor-section">
        <h4>リンク</h4>
        <div class="link-add-row">
          <input type="text" v-model="linkTargetId" placeholder="リンク先アイテムID" class="link-input">
          <button type="button" class="btn small" @click="addLink">追加</button>
        </div>
        <ul class="link-list">
          <li v-for="l in links" :key="'out-'+l.id">
            <span class="link-dir">→</span>
            <a href="#" @click.prevent="goItem(l)"><s-icon :name="typeIcon(l.type)" :size="13"></s-icon> {{ l.title || '(無題)' }}</a>
            <span v-if="l.deleted_at" class="muted">（削除済み）</span>
            <button type="button" class="tag-remove" @click="removeLink(l.id)">×</button>
          </li>
          <li v-for="l in backlinks" :key="'in-'+l.id">
            <span class="link-dir">←</span>
            <a href="#" @click.prevent="goItem(l)"><s-icon :name="typeIcon(l.type)" :size="13"></s-icon> {{ l.title || '(無題)' }}</a>
            <span class="muted">（被リンク）</span>
          </li>
          <li v-if="!links.length && !backlinks.length" class="muted">リンクはありません。本文で [[タイトル]] と書くと自動で作成されます。</li>
        </ul>
      </div>

      <!-- 添付ファイル -->
      <div v-if="form.id" class="editor-section">
        <h4>添付ファイル</h4>
        <div class="attach-row">
          <input type="file" ref="fileInput" @change="uploadFile" class="file-input">
        </div>
        <ul class="attach-list">
          <li v-for="att in attachments" :key="att.id">
            <img v-if="att.mime_type.startsWith('image/')" :src="attUrl(att.id)" class="attach-thumb" @click="window.open(attUrl(att.id),'_blank')">
            <span v-else class="attach-icon"><s-icon name="paperclip" :size="20"></s-icon></span>
            <a :href="attUrl(att.id, true)" target="_blank" rel="noopener">{{ att.original_name }}</a>
            <span class="muted">{{ fmtSize(att.size_bytes) }}</span>
            <button type="button" class="tag-remove" @click="removeAttachment(att)" title="削除">×</button>
          </li>
        </ul>
      </div>

      <!-- リビジョン -->
      <div v-if="form.id && (form.type==='note' || form.type==='journal')" class="editor-section">
        <h4 @click="toggleRevisions" class="clickable">変更履歴 {{ showRevisions ? '▾' : '▸' }}</h4>
        <ul v-if="showRevisions" class="revision-list">
          <li v-for="rev in revisions" :key="rev.id">
            <span>{{ fmtDateTime(rev.created_at) }}</span>
            <span class="muted">{{ rev.title }}</span>
            <button type="button" class="btn small" @click="restoreRevision(rev)">復元</button>
          </li>
          <li v-if="!revisions.length" class="muted">履歴はまだありません</li>
        </ul>
      </div>

      <!-- 危険操作 -->
      <div v-if="form.id" class="editor-danger">
        <button v-if="!form.deleted_at" type="button" class="btn danger" @click="trash">ゴミ箱へ移動</button>
        <template v-else>
          <button type="button" class="btn" @click="restore">復元</button>
          <button type="button" class="btn danger" @click="purge">完全に削除</button>
        </template>
      </div>
      <div v-if="error" class="error-msg">{{ error }}</div>
    </div>
    <div v-else class="loading">読み込み中…</div>
    `,
    setup(props, { emit }) {
      const form = Vue.ref(null);
      const saving = Vue.ref(false);
      const error = Vue.ref('');
      const links = Vue.ref([]);
      const backlinks = Vue.ref([]);
      const attachments = Vue.ref([]);
      const revisions = Vue.ref([]);
      const showRevisions = Vue.ref(false);
      const linkTargetId = Vue.ref('');
      const fetchingMeta = Vue.ref(false);
      const fileInput = Vue.ref(null);

      const freqSel = Vue.ref('daily');
      const targetDaysStr = Vue.ref('1,2,3,4,5');
      const targetValue = Vue.ref(1);
      const unit = Vue.ref('回');

      const blankItem = {
        id: null, type: props.type || 'note', title: '', body: '', status: 'active',
        priority: 0, pinned: 0, url: '', journal_date: props.journalDate || null,
        start_at: null, end_at: null, due_at: null, metadata: {}, tags: [], deleted_at: null,
      };

      async function load() {
        error.value = '';
        if (props.itemId) {
          try {
            const item = await SigmaApi.get('/items/' + props.itemId);
            form.value = normalizeItem(item);
            links.value = item.links || [];
            backlinks.value = item.backlinks || [];
            attachments.value = item.attachments || [];
          } catch (e) {
            error.value = e.message;
            form.value = normalizeItem(A.copy(blankItem));
          }
        } else {
          form.value = normalizeItem(A.copy(blankItem));
          links.value = []; backlinks.value = []; attachments.value = [];
        }
        syncMetaToRefs();
      }

      function normalizeItem(item) {
        item.metadata = A.normMeta(item.metadata);
        if (!Array.isArray(item.tags)) item.tags = [];
        item.tags = item.tags.map(t => typeof t === 'string' ? t : t.name);
        if (item.type === 'task' && !['todo', 'doing', 'done', 'canceled'].includes(item.status)) {
          item.status = 'todo';
        }
        return item;
      }

      function syncMetaToRefs() {
        const m = form.value ? form.value.metadata : {};
        freqSel.value = m.frequency || 'daily';
        targetDaysStr.value = (m.target_days || [1, 2, 3, 4, 5]).join(',');
        targetValue.value = m.target_value || 1;
        unit.value = m.unit || '回';
      }

      watch([freqSel, targetDaysStr, targetValue, unit], () => {
        if (!form.value || form.value.type !== 'habit') return;
        const m = form.value.metadata;
        m.frequency = freqSel.value;
        m.target_value = targetValue.value || 1;
        m.unit = unit.value;
        if (freqSel.value === 'days') {
          m.target_days = targetDaysStr.value.split(',').map(s => parseInt(s.trim(), 10)).filter(n => n >= 1 && n <= 7);
        } else {
          delete m.target_days;
        }
      });

      // datetime-local 双方向変換
      function localField(key) {
        return computed({
          get: () => A.isoToLocalInput(form.value ? form.value[key] : null),
          set: (v) => { if (form.value) form.value[key] = A.localInputToIso(v); },
        });
      }
      const dueLocal = localField('due_at');
      const startLocal = localField('start_at');
      const endLocal = localField('end_at');

      function metaField(key) {
        return computed({
          get: () => (form.value && form.value.metadata[key]) || '',
          set: (v) => { if (form.value) form.value.metadata[key] = v; },
        });
      }
      const emailsStr = computed({
        get: () => ((form.value && form.value.metadata.emails) || []).join(', '),
        set: (v) => { if (form.value) form.value.metadata.emails = v.split(',').map(s => s.trim()).filter(Boolean); },
      });
      const phonesStr = computed({
        get: () => ((form.value && form.value.metadata.phones) || []).join(', '),
        set: (v) => { if (form.value) form.value.metadata.phones = v.split(',').map(s => s.trim()).filter(Boolean); },
      });
      const linksStr = computed({
        get: () => ((form.value && form.value.metadata.links) || []).map(l => (l.label || '') + ' ' + (l.url || '')).join('\n'),
        set: (v) => {
          if (!form.value) return;
          form.value.metadata.links = v.split('\n').map(line => {
            const m = line.trim().match(/^(.*?)\s*(https?:\/\/\S+)$/);
            return m ? { label: m[1] || m[2], url: m[2] } : null;
          }).filter(Boolean);
        },
      });
      const isRead = computed({
        get: () => !!(form.value && form.value.metadata.is_read),
        set: (v) => { if (form.value) form.value.metadata.is_read = v; },
      });

      const formTags = computed({
        get: () => (form.value && form.value.tags) || [],
        set: (v) => { if (form.value) form.value.tags = v; },
      });

      async function save() {
        if (!form.value) return;
        saving.value = true;
        error.value = '';
        const f = form.value;
        const payload = {
          type: f.type, title: f.title || '', body: f.body || '', status: f.status,
          priority: f.priority, pinned: f.pinned ? 1 : 0, url: f.url || null,
          journal_date: f.journal_date, start_at: f.start_at, end_at: f.end_at,
          due_at: f.due_at, metadata: f.metadata, tags: f.tags,
        };
        try {
          let saved;
          if (f.id) {
            saved = await SigmaApi.patch('/items/' + f.id, payload);
          } else {
            saved = await SigmaApi.post('/items', payload);
          }
          const detail = await SigmaApi.get('/items/' + saved.id);
          form.value = normalizeItem(detail);
          links.value = detail.links || [];
          backlinks.value = detail.backlinks || [];
          attachments.value = detail.attachments || [];
          A.refreshTags();
          emit('saved', detail);
        } catch (e) {
          error.value = e.message + (e.fields ? '（' + Object.keys(e.fields).join(', ') + '）' : '');
        } finally {
          saving.value = false;
        }
      }

      async function fetchMeta() {
        if (!form.value || !form.value.url) { alert('URLを入力してください'); return; }
        fetchingMeta.value = true;
        try {
          const meta = await SigmaApi.post('/bookmarks/fetch-meta', { url: form.value.url });
          if (meta.title && !form.value.title) form.value.title = meta.title;
          const m = form.value.metadata;
          if (meta.description) m.og_description = meta.description;
          if (meta.site_name) m.site_name = meta.site_name;
          if (meta.final_url) form.value.url = meta.final_url;
        } catch (e) {
          alert('取得失敗: ' + e.message);
        } finally {
          fetchingMeta.value = false;
        }
      }

      async function uploadFile(event) {
        const file = event.target.files && event.target.files[0];
        if (!file || !form.value || !form.value.id) return;
        try {
          const att = await SigmaApi.upload(file, form.value.id);
          attachments.value = [...attachments.value, att];
        } catch (e) {
          alert('アップロード失敗: ' + e.message);
        } finally {
          event.target.value = '';
        }
      }

      function attUrl(id, download) {
        return SigmaApi.attachmentUrl(id, download);
      }

      async function removeAttachment(att) {
        if (!confirm('「' + att.original_name + '」を削除しますか？（他のアイテムからも参照できなくなります）')) return;
        try {
          await SigmaApi.del('/attachments/' + att.id);
          attachments.value = attachments.value.filter(a => a.id !== att.id);
        } catch (e) {
          alert(e.message);
        }
      }

      function fmtSize(bytes) {
        if (bytes < 1024) return bytes + 'B';
        if (bytes < 1048576) return Math.round(bytes / 1024) + 'KB';
        return (bytes / 1048576).toFixed(1) + 'MB';
      }

      async function toggleRevisions() {
        showRevisions.value = !showRevisions.value;
        if (showRevisions.value && form.value && form.value.id) {
          try {
            const data = await SigmaApi.get('/items/' + form.value.id + '/revisions');
            revisions.value = data.items || [];
          } catch (e) { /* ignore */ }
        }
      }

      async function restoreRevision(rev) {
        if (!confirm(A.fmtDateTime(rev.created_at) + ' の内容に復元しますか？')) return;
        try {
          await SigmaApi.post('/items/' + form.value.id + '/revisions/' + rev.id + '/restore');
          await load();
          alert('復元しました');
        } catch (e) {
          alert(e.message);
        }
      }

      async function addLink() {
        const target = linkTargetId.value.trim();
        if (!target) return;
        try {
          await SigmaApi.post('/items/' + form.value.id + '/links', { target_id: target });
          linkTargetId.value = '';
          await load();
        } catch (e) {
          alert(e.message);
        }
      }

      async function removeLink(targetId) {
        try {
          await SigmaApi.del('/items/' + form.value.id + '/links/' + targetId);
          await load();
        } catch (e) {
          alert(e.message);
        }
      }

      function goItem(l) {
        A.navigateToItem({ id: l.id, type: l.type });
      }

      async function trash() {
        if (!confirm('ゴミ箱へ移動しますか？')) return;
        try {
          await SigmaApi.del('/items/' + form.value.id);
          emit('deleted', form.value.id);
        } catch (e) {
          alert(e.message);
        }
      }

      async function restore() {
        try {
          await SigmaApi.post('/items/' + form.value.id + '/restore');
          await load();
        } catch (e) {
          alert(e.message);
        }
      }

      async function purge() {
        if (!confirm('完全に削除します。この操作は取り消せません。よろしいですか？')) return;
        try {
          await SigmaApi.del('/items/' + form.value.id + '?force=1');
          emit('deleted', form.value.id);
        } catch (e) {
          alert(e.message);
        }
      }

      watch(() => [props.itemId, props.journalDate], load, { immediate: true });

      return {
        form, saving, error, links, backlinks, attachments, revisions, showRevisions,
        linkTargetId, fetchingMeta, fileInput, freqSel, targetDaysStr, targetValue, unit,
        dueLocal, startLocal, endLocal, metaField, emailsStr, phonesStr, linksStr, isRead,
        formTags, save, fetchMeta, uploadFile, attUrl, removeAttachment, fmtSize,
        toggleRevisions, restoreRevision, addLink, removeLink, goItem, trash, restore, purge,
        typeLabel: A.typeLabel, typeIcon: A.typeIcon, fmtDateTime: A.fmtDateTime,
        window,
      };
    },
  };

  window.SigmaComponents = { MdEditor, TagInput, ItemEditor };
})();
