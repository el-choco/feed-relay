import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import Button from 'flarum/common/components/Button';
import Switch from 'flarum/common/components/Switch';
import Admin from 'flarum/common/extenders/Admin';

const tr = (key, values = {}) => app.translator.trans('el-choco-feed-relay.admin.' + key, values);

export class FeedRelayPage extends ExtensionPage {
  oninit(vnode) {
    super.oninit(vnode);
    this.data = null;
    this.editor = null;
    this.busy = false;
    this.error = '';
    this.message = '';
    this.preview = null;
    this.people = [];
    this.search = '';
    this.searching = false;
    this.searchSequence = 0;
    this.load();
  }

  onremove() { this.removed = true; clearTimeout(this.searchTimer); this.searchSequence++; }

  async request(body) {
    try {
      return await app.request({method: body ? 'POST' : 'GET', url: app.forum.attribute('apiUrl') + '/feed-relay/admin', body, errorHandler() {}});
    } catch (error) { throw error.response?.error || 'request_failed'; }
  }

  async load() {
    this.busy = true;
    this.error = '';
    try { const data = await this.request(); if (!this.removed) this.data = data; }
    catch (error) { if (!this.removed) this.error = error; }
    finally { if (!this.removed) { this.busy = false; m.redraw(); } }
  }

  async action(action, extra = {}) {
    if (this.busy) return;
    const fetchRssOnly = action === 'fetch' && !this.data.sources.find(source => source.id === extra.id)?.publish_enabled;
    if ((action === 'delete' || action === 'fetch') && !window.confirm(String(tr(fetchRssOnly ? 'fetch_rss_confirm' : action + '_confirm')))) return;
    this.busy = true;
    this.error = '';
    this.message = '';
    try {
      const data = await this.request({action, ...extra});
      if (this.removed) return;
      if (action === 'preview') this.preview = data.preview;
      else {
        this.data = data;
        if (action === 'save') this.editor = null;
        this.message = action === 'fetch' ? 'fetched' : action === 'delete' ? 'deleted' : 'saved';
      }
    } catch (error) { if (!this.removed) this.error = error; }
    finally { if (!this.removed) { this.busy = false; m.redraw(); } }
  }

  edit(source) {
    clearTimeout(this.searchTimer);
    this.searchSequence++;
    this.search = '';
    this.people = [];
    this.searching = false;
    this.preview = null;
    this.error = '';
    this.message = '';
    this.editor = source ? JSON.parse(JSON.stringify(source)) : {title: '', kind: 'flarum', url: '', publish_enabled: false, export_enabled: true, actor_id: null, tags: [], enabled: false, interval_minutes: 60, batch_limit: 3, excerpt_length: 800, initial_mode: 'new'};
  }

  searchUsers(value) {
    this.search = value;
    this.people = [];
    const sequence = ++this.searchSequence;
    clearTimeout(this.searchTimer);
    this.searching = value.trim().length >= 3;
    if (!this.searching) return;
    this.searchTimer = setTimeout(async () => {
      try {
        const users = await app.store.find('users', {filter: {q: value.trim()}, page: {limit: 10}});
        if (this.removed || sequence !== this.searchSequence) return;
        this.people = users.map(user => ({id: Number(user.id()), username: user.username(), name: user.displayName()}));
      } catch { if (!this.removed && sequence === this.searchSequence) this.error = 'request_failed'; }
      finally { if (!this.removed && sequence === this.searchSequence) { this.searching = false; m.redraw(); } }
    }, 300);
  }

  author(id) { return this.data?.authors.find(user => Number(user.id) === Number(id))?.username || (id ? '#' + id : tr('no_author')); }
  rssUrl(id) { return app.forum.attribute('baseUrl').replace(/\/$/, '') + '/feed-relay/feeds/' + id + '.xml'; }
  field(key, type = 'text', attrs = {}) {
    return m('.Form-group', [m('label', {for: 'fr-' + key}, tr(key)), m('input.FormControl', {
      id: 'fr-' + key, type, value: this.editor[key] ?? '', disabled: this.busy,
      oninput: event => { this.editor[key] = type === 'number' ? (event.target.value === '' ? null : Number(event.target.value)) : event.target.value; }, ...attrs,
    })]);
  }

  editorView() {
    const source = this.editor;
    const selected = this.people.find(user => user.id === source.actor_id);
    return m('section.FeedRelay-card.FeedRelay-editor', [
      m('h2', tr(source.id ? 'edit_source' : 'add_source')),
      this.field('title', 'text', {maxlength: 120, required: true}),
      m('.Form-group', [m('label', {for: 'fr-kind'}, tr('kind')), m('select.FormControl', {id: 'fr-kind', value: source.kind, disabled: this.busy || !!source.initialized_at || !!source.snapshot_at, onchange: e => { source.kind = e.target.value; this.preview = null; }}, [m('option', {value: 'flarum'}, tr('kind_flarum')), m('option', {value: 'feed'}, tr('kind_feed'))]), m('p.helpText', tr(source.kind === 'flarum' ? 'flarum_help' : 'feed_help'))]),
      this.field('url', 'url', {required: true, readonly: !!source.initialized_at || !!source.snapshot_at, placeholder: source.kind === 'flarum' ? 'https://www.flarumde.com' : 'https://example.org/feed.xml'}),
      (source.initialized_at || source.snapshot_at) && m('p.helpText', tr('url_locked_help')),
      m('.Form-group', Switch.component({state: source.export_enabled, disabled: this.busy, onchange: value => source.export_enabled = value}, tr('export_enabled'))),
      m('p.helpText', tr('export_help')),
      m('.Form-group', Switch.component({state: source.publish_enabled, disabled: this.busy, onchange: value => source.publish_enabled = value}, tr('publish_enabled'))),
      source.publish_enabled && m('.Form-group', [m('label', {for: 'fr-author-search'}, tr('actor_id')), m('.FeedRelay-selected', selected?.name || this.author(source.actor_id)),
        m('input.FormControl', {id: 'fr-author-search', value: this.search, disabled: this.busy, placeholder: tr('search_users'), oninput: event => this.searchUsers(event.target.value), autocomplete: 'off'}),
        this.searching && m('p.helpText', tr('searching')),
        this.people.length > 0 && m('.FeedRelay-people', this.people.map(user => m('button.Button', {type: 'button', disabled: this.busy, onclick: () => { source.actor_id = user.id; this.data.authors = [...this.data.authors.filter(a => Number(a.id) !== user.id), {id: user.id, username: user.username}]; this.people = []; this.search = ''; }}, [user.name, m('small', '@' + user.username)]))),
        !this.searching && this.search.length >= 3 && !this.people.length && m('p.helpText', tr('no_users')),
        m('p.helpText', tr('author_help')),
      ]),
      source.publish_enabled && m('.Form-group', [m('label', tr('tags')), m('.FeedRelay-tags', this.data.tags.map(tag => m('label', [m('input', {type: 'checkbox', disabled: this.busy, checked: source.tags.includes(Number(tag.id)), onchange: event => {source.tags = source.tags.filter(id => id !== Number(tag.id)); if (event.target.checked) source.tags.push(Number(tag.id));}}), (tag.parent_id ? '↳ ' : '') + tag.name]))), m('p.helpText', tr('tags_help'))]),
      m('.FeedRelay-grid', [this.field('interval_minutes', 'number', {min: 15, max: 10080, required: true}), source.publish_enabled && this.field('batch_limit', 'number', {min: 1, max: 5, required: true}), this.field('excerpt_length', 'number', {min: 0, max: 3000, required: true})]),
      source.publish_enabled && m('.Form-group', [m('label', {for: 'fr-initial'}, tr('initial_mode')), m('select.FormControl', {id: 'fr-initial', value: source.initial_mode, disabled: this.busy || !!source.initialized_at, onchange: e => source.initial_mode = e.target.value}, [m('option', {value: 'new'}, tr('initial_new')), m('option', {value: 'latest'}, tr('initial_latest'))]), m('p.helpText', tr('initial_help'))]),
      m('.Form-group', Switch.component({state: source.enabled, disabled: this.busy, onchange: value => source.enabled = value}, tr('source_enabled'))),
      m('.FeedRelay-actions', [Button.component({className: 'Button Button--primary', disabled: this.busy || (!source.publish_enabled && !source.export_enabled) || (source.publish_enabled && (!source.actor_id || !source.tags.length)), onclick: () => this.action('save', {source})}, tr('save')),
        Button.component({className: 'Button', disabled: this.busy || !source.url, onclick: () => this.action('preview', {url: source.url, kind: source.kind, excerpt_length: source.excerpt_length})}, tr('preview')),
        Button.component({className: 'Button', disabled: this.busy, onclick: () => { this.editor = null; this.preview = null; this.searchSequence++; clearTimeout(this.searchTimer); }}, tr('cancel'))]),
    ]);
  }

  content() {
    return m('.FeedRelay', [
      m('section.FeedRelay-banner', [m('i.fas.fa-rss', {'aria-hidden': 'true'}), m('div', [m('h2', 'Feed Relay'), m('p', tr('intro'))])]),
      this.error && m('.Alert.Alert--error', {role: 'alert'}, tr('errors.' + this.error)),
      this.message && m('.Alert.Alert--success', {role: 'status'}, tr(this.message)),
      !this.data ? m('p', tr('loading')) : [
        m('section.FeedRelay-card', [m('.FeedRelay-actions', [Switch.component({state: this.data.enabled, disabled: this.busy, onchange: enabled => this.action('toggle', {enabled})}, tr('automation')),
          Button.component({className: 'Button', disabled: this.busy || !!this.editor, onclick: () => this.edit(null)}, tr('add_source')),
          Button.component({className: 'Button', disabled: this.busy || !!this.editor, onclick: () => this.load()}, tr('refresh'))]),
          m('p.helpText', tr('scheduler_help')),
          m('p.helpText', [tr('runner'), ': ', this.data.runner_at ? this.data.runner_at + ' UTC' : tr('never')]),
        ]),
        this.editor && this.editorView(),
        this.preview && m('section.FeedRelay-card', [m('h3', tr('preview')), m('p.helpText', tr('preview_help')),
          this.preview.length ? this.preview.map(item => m('article.FeedRelay-preview', [m('a', {href: item.url, target: '_blank', rel: 'noopener noreferrer'}, item.title), m('p', item.excerpt)])) : m('p', tr('empty_feed'))]),
        ...this.data.sources.map(source => m('section.FeedRelay-card', [m('.FeedRelay-sourceHeading', [m('h3', source.title), m('span.FeedRelay-badge', tr(source.enabled ? 'active' : 'paused'))]),
          m('p.FeedRelay-url', source.url),
          m('.FeedRelay-meta', [m('span', tr(source.kind === 'flarum' ? 'kind_flarum' : 'kind_feed')), source.publish_enabled && m('span', this.author(source.actor_id)), source.publish_enabled && m('span', source.tags.map(id => this.data.tags.find(t => Number(t.id) === id)?.name || '#' + id).join(' · ')), m('span', tr('counts', {published: source.published, pending: source.pending}))]),
          source.export_enabled && m('.FeedRelay-rss', [m('strong', tr('rss_address')), m('a', {href: this.rssUrl(source.id), target: '_blank', rel: 'noopener noreferrer'}, this.rssUrl(source.id)), !source.snapshot_at && m('p.helpText', tr('rss_not_ready'))]),
          m('p.helpText', [tr('last_check'), ': ', source.last_checked_at ? source.last_checked_at + ' UTC' : tr('never')]),
          source.last_result && m('p', {className: /^(ok|ready):/.test(source.last_result) ? 'FeedRelay-ok' : 'FeedRelay-error'}, source.last_result.startsWith('ok:') ? tr('published_count', {count: source.last_result.slice(3)}) : source.last_result.startsWith('ready:') ? tr('rss_count', {count: source.last_result.slice(6)}) : tr('errors.' + source.last_result)),
          m('.FeedRelay-actions', [Button.component({className: 'Button', disabled: this.busy || !!this.editor, onclick: () => this.edit(source)}, tr('edit')),
            Button.component({className: 'Button', disabled: this.busy || !!this.editor, onclick: () => this.action('preview', {url: source.url, kind: source.kind, excerpt_length: source.excerpt_length})}, tr('preview')),
            Button.component({className: 'Button Button--primary', disabled: this.busy || !!this.editor || !this.data.enabled || !source.enabled, onclick: () => this.action('fetch', {id: source.id})}, tr(source.publish_enabled ? 'fetch' : 'fetch_rss')),
            Button.component({className: 'Button Button--danger', disabled: this.busy || !!this.editor, onclick: () => this.action('delete', {id: source.id})}, tr('delete'))]),
        ])),
        !this.data.sources.length && !this.editor && m('p.FeedRelay-empty', tr('empty_sources')),
        this.data.recent.length > 0 && m('section.FeedRelay-card', [m('h3', tr('recent')), ...this.data.recent.map(item => m('p', [m('a', {href: app.forum.attribute('baseUrl') + '/d/' + item.discussion_id, target: '_blank', rel: 'noopener noreferrer'}, (this.data.sources.find(s => s.id === Number(item.source_id))?.title || 'Feed') + ' · #' + item.discussion_id), ' · ' + item.published_at + ' UTC']))]),
      ],
    ]);
  }
}

export const extend = [new Admin().page(FeedRelayPage)];
