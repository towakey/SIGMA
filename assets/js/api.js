/* SIGMA API クライアント */
(function () {
  const cfg = window.__SIGMA__ || { base: '', apiBase: '/api/v1' };

  const api = {
    base: cfg.apiBase,
    csrfToken: null,

    url(path) {
      return this.base + path;
    },

    async request(method, path, body, opts) {
      opts = opts || {};
      const headers = {};
      if (body !== undefined && !(body instanceof FormData)) {
        headers['Content-Type'] = 'application/json';
      }
      if (api.csrfToken) {
        headers['X-CSRF-Token'] = api.csrfToken;
      }
      const res = await fetch(api.url(path), {
        method: method,
        headers: headers,
        body: body === undefined ? undefined : (body instanceof FormData ? body : JSON.stringify(body)),
        credentials: 'same-origin',
      });
      let data = null;
      const text = await res.text();
      try {
        data = text ? JSON.parse(text) : null;
      } catch (e) {
        data = null;
      }
      if (!data) {
        const err = new Error('サーバーエラー (' + res.status + ')');
        err.status = res.status;
        throw err;
      }
      if (!data.ok) {
        if (res.status === 401 && !opts.noAuthRedirect) {
          if (window.SigmaApp) window.SigmaApp.onUnauthorized();
        }
        const err = new Error((data.error && data.error.message) || 'エラーが発生しました');
        err.status = res.status;
        err.code = data.error && data.error.code;
        err.fields = data.error && data.error.fields;
        throw err;
      }
      return data.data;
    },

    get(path) { return this.request('GET', path); },
    post(path, body) { return this.request('POST', path, body === undefined ? {} : body); },
    patch(path, body) { return this.request('PATCH', path, body); },
    put(path, body) { return this.request('PUT', path, body); },
    del(path) { return this.request('DELETE', path); },

    upload(file, itemId) {
      const fd = new FormData();
      fd.append('file', file);
      if (itemId) fd.append('item_id', itemId);
      return this.post('/attachments', fd);
    },

    attachmentUrl(id, download) {
      return this.url('/attachments/' + id + '/file') + (download ? '?download=1' : '');
    },
  };

  window.SigmaApi = api;
})();
