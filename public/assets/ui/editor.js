/*
 * The page editor. It starts GrapesJS with its own panels, joins the bar above it to the editor, and saves.
 *
 * What GrapesJS needs comes in the JSON block `#editor-data`, written by the server. The panels are not touched here: they
 * are GrapesJS's, and `editor.css` only gives them the colours of the admin.
 *
 * It is a module, so it runs after the plugin files of the page, which are classic scripts and modules before it.
 */
(function () {
  'use strict';

  var data = JSON.parse(document.getElementById('editor-data').textContent);
  var L = data.labels;

  function meta(name) {
    var el = document.querySelector('meta[name="' + name + '"]');
    return el ? el.getAttribute('content') : '';
  }

  function toast(type, message) {
    window.dispatchEvent(new CustomEvent('hyper:toast', { detail: { type: type, message: message } }));
  }

  /* ---- The page ---------------------------------------------------------------------------------------------- */

  var project = null;
  try { project = JSON.parse(data.project || 'null'); } catch (e) { console.error('The stored page could not be read, so the editor starts empty.', e); }
  if (!project || (Array.isArray(project) && project.length === 0)) {
    // A page made in the entry form or by the API has HTML and no project data. The editor opens that HTML, because starting
    // from the greeting would let the next save replace the page with it.
    var stored = new DOMParser().parseFromString(data.html || '', 'text/html').body.innerHTML.trim();
    project = stored !== ''
      ? { pages: [{ component: stored + (data.css ? '<style>' + data.css + '</style>' : '') }] }
      : { pages: [{ component: '<h1 style="text-align:center">' + L.hello + '</h1>' }] };
  }

  var dark = document.documentElement.getAttribute('data-theme') === 'dark'
    || (document.documentElement.getAttribute('data-theme') === null && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);

  /* ---- The models and their fields, which the person can pick from ---------------------------------------------- */

  // The list comes from the models API, which answers a signed-in editor with the models that person may read. If it cannot be
  // had, the lists are empty and the names are typed, as they were before the lists existed.
  var modelList = null;
  function models() {
    if (!modelList) {
      var body = new FormData();
      body.append('draw', '1');
      body.append('length', '-1');
      var headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
      headers[meta('csrf-header')] = meta('csrf-token');
      modelList = fetch(data.models, { method: 'POST', headers: headers, body: body, credentials: 'same-origin' })
        .then(function (response) { if (!response.ok) throw new Error(String(response.status)); return response.json(); })
        .then(function (answer) {
          return (answer.data || []).map(function (model) {
            var fields = [];
            try { fields = typeof model.fields === 'string' ? JSON.parse(model.fields) : model.fields; } catch (e) { fields = []; }
            return {
              id: String(model.id),
              name: String(model.name),
              fields: (Array.isArray(fields) ? fields : []).filter(function (f) { return f && f.id; }).map(function (f) { return { id: String(f.id), label: String(f.label || f.id) }; }),
            };
          });
        })
        .catch(function (error) { console.error('The models could not be listed, so their names are typed.', error); modelList = null; return []; });
    }
    return modelList;
  }

  var pickCount = 0;
  var MODEL_ATTRIBUTE = 'data-hyper-query-model-id';

  // A text field that suggests names as the person types. `source` is `models`, or `fields` for the fields of the chosen model.
  function pickPlugin(editor) {
    editor.Traits.addType('hyper-pick', {
      eventCapture: [],
      onEvent: function () {},
      createInput: function (opts) {
        var component = opts.component;
        var name = opts.trait.get('name');
        var source = opts.trait.get('source');
        var wrap = make('span', 'editor-pick');
        var input = make('input');
        var suggestions = make('datalist');
        suggestions.id = 'hyper-pick-' + (++pickCount);
        input.setAttribute('list', suggestions.id);
        input.setAttribute('autocomplete', 'off');
        wrap.appendChild(input);
        wrap.appendChild(suggestions);

        function current(attribute) { var all = component.get('attributes') || {}; return all[attribute] === undefined ? '' : String(all[attribute]); }
        function suggest() {
          models().then(function (all) {
            var items = source === 'models'
              ? all.map(function (m) { return { value: m.id, label: m.name }; })
              : ((all.filter(function (m) { return m.id === current(MODEL_ATTRIBUTE); })[0] || {}).fields || []).map(function (f) { return { value: f.id, label: f.label }; });
            suggestions.textContent = '';
            items.forEach(function (item) {
              var option = document.createElement('option');
              option.value = item.value;
              option.label = item.label;
              suggestions.appendChild(option);
            });
          });
        }
        input.value = current(name);
        suggest();
        input.addEventListener('change', function () {
          var next = {};
          next[name] = input.value.trim();
          component.addAttributes(next);
        });

        // Another choice, or an undo, changes the attributes, and the fields to suggest follow the model.
        function refresh() {
          if (!wrap.isConnected) { component.off('change:attributes', refresh); return; }
          if (document.activeElement !== input) input.value = current(name);
          suggest();
        }
        component.on('change:attributes', refresh);
        return wrap;
      },
    });
  }

  /* ---- A meta tag, with the traits that make it read a field of an entry ---------------------------------------- */

  var ENTRY_ICON = '<svg height="32px" width="32px" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 448 512"><path d="M448 80v48c0 44.2-100.3 80-224 80S0 172.2 0 128V80C0 35.8 100.3 0 224 0s224 35.8 224 80zM393.2 214.7c20.8-7.4 39.9-16.9 54.8-28.6V288c0 44.2-100.3 80-224 80S0 332.2 0 288V186.1c14.9 11.8 34 21.2 54.8 28.6C99.7 230.7 159.5 240 224 240s124.3-9.3 169.2-25.3zM0 346.1c14.9 11.8 34 21.2 54.8 28.6C99.7 390.7 159.5 400 224 400s124.3-9.3 169.2-25.3c20.8-7.4 39.9-16.9 54.8-28.6V432c0 44.2-100.3 80-224 80S0 476.2 0 432V346.1z"/></svg>';

  function metaTagPlugin(editor) {
    var label = function (name) { return L['query_' + name.replace(/-/g, '_')] || name; };
    var query = [
      { type: 'hyper-pick', source: 'models', name: MODEL_ATTRIBUTE, label: label('model-id') },
      { type: 'hyper-pick', source: 'fields', name: 'data-hyper-query-find-field', label: label('find-field') },
      { type: 'text', name: 'data-hyper-query-find-value', label: label('find-value'), placeholder: '{uri-query-param}' },
      { type: 'hyper-pick', source: 'fields', name: 'data-hyper-query-return-field', label: label('return-field') },
    ];
    editor.Components.addType('meta-tag', {
      isComponent: function (el) { return el.tagName === 'META' ? { type: 'meta-tag' } : false; },
      model: {
        defaults: {
          tagName: 'meta',
          name: 'Meta',
          droppable: false,
          traits: [{ type: 'text', name: 'name' }, { type: 'text', name: 'property' }, { type: 'text', name: 'content' }].concat(query),
        },
      },
    });

    // A meta tag that is ready to ask for a field of an entry. The server fills its content when the page is shown.
    editor.Blocks.add('hyper-entry-value', {
      label: L.entryValue,
      category: 'Hyper',
      media: ENTRY_ICON,
      content: {
        type: 'meta-tag',
        attributes: { name: 'description', content: '', 'data-hyper-query-model-id': '', 'data-hyper-query-find-field': '', 'data-hyper-query-find-value': '', 'data-hyper-query-return-field': '' },
      },
    });
  }

  /* ---- Any attribute of the selected element, in the settings panel --------------------------------------------- */

  // The id, the classes and the style have their own places in the editor, and the `data-gjs-` ones are the editor's own. The
  // `data-hyper-query-` ones of a meta tag are chosen with the pickers. A name that starts with two underscores is a note
  // that GrapesJS keeps for itself.
  function hiddenAttribute(name) {
    return name === 'id' || name === 'class' || name === 'style' || name.indexOf('data-gjs-') === 0 || name.indexOf('data-hyper-query-') === 0 || name.indexOf('__') === 0;
  }
  var ATTRIBUTE_NAME = /^[A-Za-z_:][-A-Za-z0-9_:.]*$/;

  function make(tag, className, text) {
    var el = document.createElement(tag);
    if (className) el.className = className;
    if (text) el.textContent = text;
    return el;
  }

  function attributesPlugin(editor) {
    editor.Traits.addType('hyper-attributes', {
      eventCapture: [],
      noLabel: true,
      onEvent: function () {},
      createInput: function (opts) {
        var component = opts.component;
        var box = make('div', 'editor-attrs');
        box.appendChild(make('div', 'editor-attrs-title', L.attributes));
        var list = make('div', 'editor-attrs-list');
        var add = make('button', 'btn', L.addAttribute);
        add.type = 'button';
        box.appendChild(list);
        box.appendChild(add);
        var writing = false;

        // The rows are written to the element each time one changes. A value that was not touched keeps its type, so a
        // flag such as `controls` is not turned into the text "true".
        function write() {
          var raw = component.get('attributes') || {};
          var next = {};
          Object.keys(raw).forEach(function (name) { if (hiddenAttribute(name)) next[name] = raw[name]; });
          var taken = {};
          list.querySelectorAll('.editor-attr').forEach(function (row) {
            var name = row.querySelector('[data-attr="name"]').value.trim();
            var value = row.querySelector('[data-attr="value"]').value;
            var bad = name !== '' && (!ATTRIBUTE_NAME.test(name) || hiddenAttribute(name) || taken[name]);
            row.setAttribute('data-bad', bad ? 'true' : 'false');
            if (name === '' || bad) return;
            taken[name] = true;
            next[name] = raw[name] !== undefined && String(raw[name]) === value ? raw[name] : value;
          });
          writing = true;
          component.setAttributes(next);
          writing = false;
        }

        function row(name, value) {
          var item = make('div', 'editor-attr');
          var key = make('input', 'input');
          key.setAttribute('data-attr', 'name');
          key.placeholder = L.attributeName;
          key.setAttribute('aria-label', L.attributeName);
          key.value = name;
          var val = make('input', 'input');
          val.setAttribute('data-attr', 'value');
          val.placeholder = L.attributeValue;
          val.setAttribute('aria-label', L.attributeValue);
          val.value = value;
          var drop = make('button', 'btn quiet icon-only', '×');
          drop.type = 'button';
          drop.setAttribute('aria-label', L.removeAttribute);
          drop.title = L.removeAttribute;
          drop.addEventListener('click', function () { list.removeChild(item); write(); });
          key.addEventListener('change', write);
          val.addEventListener('change', write);
          item.appendChild(key);
          item.appendChild(val);
          item.appendChild(drop);
          list.appendChild(item);
          return key;
        }

        function fill() {
          list.textContent = '';
          var raw = component.get('attributes') || {};
          Object.keys(raw).forEach(function (name) {
            if (!hiddenAttribute(name)) row(name, String(raw[name]));
          });
        }
        fill();
        add.addEventListener('click', function () { row('', '').focus(); });

        // An undo or a change from another part of the editor shows here too, unless this panel is the one writing.
        function refresh() {
          if (!box.isConnected) { component.off('change:attributes', refresh); return; }
          if (!writing) fill();
        }
        component.on('change:attributes', refresh);
        return box;
      },
    });

    editor.on('component:selected', function (component) {
      if (component && !component.getTrait('hyper-attributes')) {
        component.addTrait({ type: 'hyper-attributes', name: 'hyper-attributes', label: L.attributes });
      }
    });
  }

  /* ---- The heading and paragraph types, for a site without the Bootstrap blocks ---------------------------------- */

  // The Bootstrap blocks plugin registers the types `header` (an h1 unless the tag is stored) and `paragraph` (a p), and a page
  // saved while it was loaded names them. A component of a type that no plugin registered is drawn as a plain div, and it is
  // saved as one, so on a site without that plugin the headings and paragraphs of such a page would be lost. These two types
  // only keep the tags. They have no `isComponent`, so nothing new is given the type.
  function plainTypesPlugin(editor) {
    var text = editor.Components.getType('text').model;
    [['header', 'Header', 'h1'], ['paragraph', 'Paragraph', 'p']].forEach(function (type) {
      editor.Components.addType(type[0], {
        extend: 'text',
        model: { defaults: Object.assign({}, text.prototype.defaults, { 'custom-name': type[1], tagName: type[2] }) },
      });
    });
  }

  /* ---- The editor --------------------------------------------------------------------------------------------- */

  // The component types that only the Bootstrap plugins register, besides `header` and `paragraph`, which the plain types above
  // cover. `row` is left out because the table rows of GrapesJS have that name too.
  var bootstrapType = /^(bs-.*|alert|badge|button|card|carousel-.*|checkbox|class|collapse|column|container|content|dropdown|form|input|media|radio|select|select-options|textarea)$/;

  function savedWithBootstrap(node) {
    if (Array.isArray(node)) return node.some(savedWithBootstrap);
    if (!node || typeof node !== 'object') return false;
    if (typeof node.type === 'string' && bootstrapType.test(node.type)) return true;
    return savedWithBootstrap(node.pages) || savedWithBootstrap(node.frames) || savedWithBootstrap(node.component) || savedWithBootstrap(node.components);
  }

  var plugins = [
    'grapesjs-parser-postcss', 'grapesjs-custom-code', 'grapesjs-tui-image-editor', 'grapesjs-style-gradient', 'grapesjs-style-bg', 'grapesjs-style-filter',
  ];
  // The Bootstrap blocks need a Bootstrap stylesheet to look like anything, so they are offered only on a site that loads one.
  // A page that was saved with their components still needs the types they register, or it would be drawn and saved as plain
  // divs, so the plugins also load for such a page, and the blocks they add are taken away again.
  if (data.bootstrap || savedWithBootstrap(project)) {
    var blocksBefore = [];
    plugins.push(function (editor) { blocksBefore = editor.Blocks.getAll().map(function (block) { return block.getId(); }); });
    plugins.push('grapesjs-blocks-bootstrap-5', 'grapesjs-bootstrap-grid-system', 'grapesjs-bootstrap-typography', 'grapesjs-bootstrap-button', 'grapesjs-bootstrap-navbar',
      'grapesjs-bootstrap-card', 'grapesjs-bootstrap-accordion', 'grapesjs-bootstrap-carousel', 'grapesjs-bootstrap-forms', 'grapesjs-bootstrap-badge',
      'grapesjs-bootstrap-breadcrumb', 'grapesjs-bootstrap-alert', 'grapesjs-bootstrap-dropdown');
    if (!data.bootstrap) {
      plugins.push(function (editor) {
        editor.Blocks.getAll().map(function (block) { return block.getId(); }).forEach(function (id) {
          if (blocksBefore.indexOf(id) === -1) editor.Blocks.remove(id);
        });
      });
    }
  } else {
    plugins.push(plainTypesPlugin);
  }
  plugins.push(pickPlugin, metaTagPlugin, attributesPlugin);

  var csrfParams = {};
  csrfParams[data.csrf.name] = data.csrf.hash;

  var editor = window.grapesjs.init({
    container: '#gjs',
    height: '100%',
    width: 'auto',
    fromElement: false,
    storageManager: false,
    projectData: project,
    plugins: plugins,
    pluginsOpts: {
      'grapesjs-blocks-bootstrap-5': { blocks: { container: false, row: false, column: false, card: false } },
      'grapesjs-custom-code': { propsCustomCode: { attributes: { 'data-gjs-type': 'custom-code' } } },
      // The image editor fetches its own scripts when it opens, and its default is a CDN, so it is pointed at the copies in the module.
      'grapesjs-tui-image-editor': {
        upload: true,
        script: ['tui-code-snippet.min.js', 'tui-color-picker.min.js', 'tui-image-editor.min.js'].map(function (file) { return data.tui + file; }),
        style: ['tui-color-picker.min.css', 'tui-image-editor.min.css'].map(function (file) { return data.tui + file; }),
      },
    },
    // GrapesJS adds `body { background-color: #fff }` to the canvas after the site's own styles, and it would win over the
    // site's body background. An empty string removes it, so the canvas shows the background that the page has.
    canvas: { frameStyle: '', styles: data.canvas.styles.head, scripts: data.canvas.scripts.head },
    selectorManager: { componentFirst: true },
    deviceManager: {
      devices: [
        { id: 'desktop', name: L.desktop, width: '' },
        { id: 'tablet', name: L.tablet, width: '768px', widthMedia: '992px' },
        { id: 'mobileLandscape', name: L.mobileLandscape, width: '568px', widthMedia: '768px' },
        { id: 'mobilePortrait', name: L.mobilePortrait, width: '375px', widthMedia: '480px' },
      ],
    },
    assetManager: {
      upload: data.upload,
      uploadName: 'files',
      params: csrfParams,
      // Images are chosen from the media library, which also takes uploads. The editor's own dialog is not shown.
      custom: {
        open: function (props) {
          if (!window.HyperMedia) { toast('bad', L.libraryMissing); props.close(); return; }
          window.HyperMedia.pick({ accept: 'image', multiple: false, title: L.chooseImage }).then(function (files) {
            if (!files.length) { props.close(); return; }
            var target = props.options && props.options.target;
            props.select({ type: 'image', src: files[0].url, name: files[0].name }, true);
            // The alt text written in the library goes onto the picture. A file with none leaves what the picture has.
            if (files[0].alt && target && target.is && target.is('image')) target.addAttributes({ alt: files[0].alt });
          });
        },
        close: function () {},
      },
    },
  });

  // Filters are in the style manager, in the section of the extras, besides the ones it has.
  editor.StyleManager.addProperty('extra', { extend: 'filter' });
  editor.StyleManager.addProperty('extra', { extend: 'filter', property: 'backdrop-filter' });

  /* ---- When the editor has loaded ---------------------------------------------------------------------------- */

  editor.on('load', function () {
    // The bar above the editor has the device buttons, so the device selector of GrapesJS would be a second one.
    editor.Panels.removePanel('devices-c');

    // The scripts that sites add to every page, which the canvas runs so the page looks as it will.
    var doc = editor.Canvas.getDocument();

    // The styles that sites place at the end of the page, which the public page loads after its content.
    (data.canvas.styles.body || []).forEach(function (url) {
      var link = doc.createElement('link');
      link.rel = 'stylesheet';
      link.href = url;
      link.setAttribute('data-no-export', 'true');
      doc.body.appendChild(link);
    });

    (data.canvas.scripts.body || []).forEach(function (url) {
      var script = doc.createElement('script');
      script.src = url;
      script.setAttribute('data-no-export', 'true');
      doc.body.appendChild(script);
    });
  });

  /* ---- The parts of the site, around the page -------------------------------------------------------------------- */

  // The header and the footer of a page are entries of their own, and the head code is a setting. The canvas shows them as
  // plain HTML around the page, so the person sees the whole of it. They are not components of the editor, so they are not in
  // the layers, the style rules, the undo list or anything that is saved, and the person cannot select or change them here.
  var parts = Array.isArray(data.parts) ? data.parts : [];
  var partElements = {};

  function partSource(html) {
    var source = new DOMParser().parseFromString(html || '', 'text/html');
    // A script of a part would change the page that the editor reads back, so none is run.
    source.querySelectorAll('script').forEach(function (el) { el.parentNode.removeChild(el); });
    return source;
  }

  function renderParts(doc) {
    var wrapper = editor.getWrapper().getEl();
    if (!wrapper || !wrapper.parentNode) return;
    var body = wrapper.parentNode;
    var after = wrapper.nextSibling;

    parts.forEach(function (part) {
      // The CSS of a part is part of the cascade of the site, so it is always on. It goes in the head, after the styles of
      // the site and before the rules of the page, as on the public page.
      if (part.css) {
        var style = doc.createElement('style');
        style.setAttribute('data-hyper-part', part.id);
        style.textContent = part.css;
        doc.head.appendChild(style);
      }

      var source = partSource(part.html);

      if (part.kind === 'head') {
        source.querySelectorAll('link[rel~="stylesheet"], style').forEach(function (el) {
          var copy = doc.importNode(el, true);
          copy.setAttribute('data-hyper-part', part.id);
          doc.head.appendChild(copy);
        });
        return;
      }

      var header = part.kind === 'header';
      if (!header && part.kind !== 'footer') return;

      partElements[part.id] = [];
      Array.prototype.slice.call(source.body.childNodes).forEach(function (node) {
        var copy = doc.importNode(node, true);
        if (copy.nodeType === 1) {
          copy.setAttribute('data-hyper-part', part.id);
          partElements[part.id].push(copy);
        }
        // A header goes above the page and a footer below it, in the order of their entries.
        if (header) body.insertBefore(copy, wrapper);
        else body.insertBefore(copy, after);
      });
    });
  }

  // The parts are for looking at. A click on a link or a button of a part must not take the canvas to another page, and GrapesJS
  // only stops the clicks whose target is a link itself, so a click on the picture inside a link would.
  function lockPart(el) {
    ['click', 'submit', 'dragstart'].forEach(function (name) {
      el.addEventListener(name, function (event) { event.preventDefault(); event.stopPropagation(); }, true);
    });
  }

  // An outline and a badge show over the part under the pointer, with a button that opens that part in the editor. The page
  // that is open asks first when it has changes that are not saved, because the button leaves it.
  function partBadge(doc) {
    var win = doc.defaultView;
    var byId = {};
    parts.forEach(function (part) { byId[part.id] = part; });

    var style = doc.createElement('style');
    style.setAttribute('data-hyper-part-ui', 'true');
    style.textContent = [
      '[data-hyper-part], [data-hyper-part] * { cursor: default !important; }',
      '[data-hyper-part][data-hyper-part-hidden] { display: none !important; }',
      '.hyper-part-box { position: absolute; z-index: 2147483000; pointer-events: none; outline: 2px dashed #8a9a00; outline-offset: -2px; }',
      '.hyper-part-badge { position: absolute; top: 0; right: 0; display: flex; align-items: center; gap: 8px; max-width: 100%; padding: 4px 6px 4px 10px; background: #111; color: #fff; font: 12px/1.3 system-ui, sans-serif; pointer-events: auto; }',
      '.hyper-part-badge small { color: #bbb; font-size: 11px; }',
      '.hyper-part-badge button { font: inherit; padding: 2px 8px; border: 0; border-radius: 3px; background: #d4f53c; color: #111; cursor: pointer !important; }',
    ].join(' ');
    doc.head.appendChild(style);

    var box = doc.createElement('div');
    box.className = 'hyper-part-box';
    box.style.display = 'none';
    var badge = doc.createElement('div');
    badge.className = 'hyper-part-badge';
    box.appendChild(badge);
    doc.body.appendChild(box);

    var current = null;
    function hide() { box.style.display = 'none'; current = null; }

    function show(id) {
      // An element taken out of the flow, such as a skip link kept above the page until it is focused, is not part of what the
      // person sees, and it would stretch the outline off the screen.
      var inFlow = (partElements[id] || []).filter(function (el) { return !/^(absolute|fixed)$/.test(win.getComputedStyle(el).position); });
      var rects = inFlow.map(function (el) { return el.getBoundingClientRect(); }).filter(function (r) { return r.width > 0 && r.height > 0; });
      if (!rects.length) { hide(); return; }
      var top = Math.max(win.pageYOffset * -1, Math.min.apply(null, rects.map(function (r) { return r.top; })));
      var left = Math.max(win.pageXOffset * -1, Math.min.apply(null, rects.map(function (r) { return r.left; })));
      var bottom = Math.max.apply(null, rects.map(function (r) { return r.bottom; }));
      var right = Math.max.apply(null, rects.map(function (r) { return r.right; }));
      box.style.top = (top + win.pageYOffset) + 'px';
      box.style.left = (left + win.pageXOffset) + 'px';
      box.style.width = (right - left) + 'px';
      box.style.height = (bottom - top) + 'px';
      box.style.display = 'block';

      if (current === id) return;
      current = id;
      var part = byId[id];
      badge.textContent = '';
      var title = doc.createElement('span');
      title.textContent = part.title;
      badge.appendChild(title);
      if (part.scripts) {
        var note = doc.createElement('small');
        note.textContent = L.partScripts;
        badge.appendChild(note);
      }
      var edit = doc.createElement('button');
      edit.type = 'button';
      edit.textContent = L.editPart;
      edit.addEventListener('click', function () { window.location.assign(part.edit); });
      badge.appendChild(edit);
    }

    // GrapesJS listens for the pointer on the body of the canvas and stops the event there, so this listens in the capture phase,
    // which runs first. Without it the badge would show only while a component is being dragged, when GrapesJS lets go.
    doc.addEventListener('mouseover', function (event) {
      var target = event.target;
      var inPart = target.closest ? target.closest('[data-hyper-part]') : null;
      if (inPart && inPart.getAttribute('data-hyper-part') in byId && inPart.tagName !== 'STYLE' && inPart.tagName !== 'LINK') show(Number(inPart.getAttribute('data-hyper-part')));
      else if (!(target.closest && target.closest('.hyper-part-box'))) hide();
    }, true);
    doc.documentElement.addEventListener('mouseleave', hide);
    // A new screen size moves the parts, so the outline would be in the wrong place.
    editor.on('change:device', hide);
  }

  // The button in the bar hides the header and the footer, for a person who wants the page alone. Their CSS stays, so the page
  // keeps the look it has on the site. The choice is kept in the browser, and the editor works without it.
  var partsButton = document.getElementById('editor-parts');
  var partsOn = true;
  try { partsOn = window.localStorage.getItem('hyper.editor.parts') !== 'off'; } catch (e) { /* The choice is not kept. */ }

  function showParts(on) {
    Object.keys(partElements).forEach(function (id) {
      partElements[id].forEach(function (el) {
        if (on) el.removeAttribute('data-hyper-part-hidden');
        else el.setAttribute('data-hyper-part-hidden', 'true');
      });
    });
    if (partsButton) partsButton.setAttribute('aria-pressed', on ? 'true' : 'false');
  }

  if (partsButton) {
    partsButton.addEventListener('click', function () {
      partsOn = !partsOn;
      showParts(partsOn);
      try { window.localStorage.setItem('hyper.editor.parts', partsOn ? 'on' : 'off'); } catch (e) { /* The choice is not kept. */ }
    });
  }

  editor.on('load', function () {
    var doc = editor.Canvas.getDocument();
    renderParts(doc);
    Object.keys(partElements).forEach(function (id) { partElements[id].forEach(lockPart); });
    showParts(partsOn);
    partBadge(doc);
  });

  /* ---- A search above the blocks -------------------------------------------------------------------------------- */

  // It keeps the blocks that have the words in their name or in the name of their group. The panel of the blocks is drawn the
  // first time it is opened, so the box is put in then.
  function plain(text) { return String(text || '').replace(/<[^>]*>/g, '').toLowerCase(); }
  editor.on('run:open-blocks', function () {
    var holder = editor.getContainer().querySelector('.gjs-blocks-cs');
    // Drawing the blocks again replaces what is in the holder, so the box goes beside it, in the panel that holds it.
    if (!holder || holder.parentNode.querySelector('.editor-search')) return;
    var search = document.createElement('div');
    search.className = 'editor-search';
    var field = document.createElement('input');
    field.type = 'search';
    field.className = 'input';
    field.placeholder = L.searchBlocks;
    field.setAttribute('aria-label', L.searchBlocks);
    search.appendChild(field);
    holder.parentNode.insertBefore(search, holder);
    field.addEventListener('input', function () {
      var words = field.value.trim().toLowerCase();
      if (words === '') { editor.Blocks.render(); return; }
      editor.Blocks.render(editor.Blocks.getAll().filter(function (block) {
        return plain(block.getLabel()).indexOf(words) !== -1 || plain(block.getCategoryLabel()).indexOf(words) !== -1;
      }));
    });
  });

  /* ---- The bar above the editor ------------------------------------------------------------------------------- */

  var devices = document.getElementById('editor-devices');
  devices.addEventListener('click', function (event) {
    var button = event.target.closest('button[data-device]');
    if (!button) return;
    editor.setDevice(button.getAttribute('data-device'));
    devices.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b === button ? 'true' : 'false'); });
  });

  var undo = document.getElementById('editor-undo');
  var redo = document.getElementById('editor-redo');
  var state = document.getElementById('editor-state');
  // The count that GrapesJS keeps does not move for every change, so the editor keeps its own: any update after the load.
  var changed = false;
  var loaded = false;
  editor.on('load', function () { loaded = true; });
  function history() {
    undo.disabled = !editor.UndoManager.hasUndo();
    redo.disabled = !editor.UndoManager.hasRedo();
    state.textContent = changed ? L.unsaved : '';
  }
  undo.addEventListener('click', function () { editor.UndoManager.undo(); history(); });
  redo.addEventListener('click', function () { editor.UndoManager.redo(); history(); });
  editor.on('update undo redo', function () { if (loaded) changed = true; history(); });

  window.addEventListener('beforeunload', function (event) {
    if (changed) { event.preventDefault(); event.returnValue = ''; }
  });

  /* ---- Import: paste HTML, with its style, in place of the page ------------------------------------------------- */

  editor.Commands.add('hyper-import', {
    run: function (ed) {
      var box = document.createElement('div');
      var area = document.createElement('textarea');
      area.className = 'editor-import';
      area.setAttribute('aria-label', L.import);
      area.placeholder = L.importHelp;
      // It opens with the page as it is, so a part of it can be changed and put back.
      area.value = ed.getHtml() + '<style>' + ed.getCss({ avoidProtected: true }) + '</style>';
      var go = document.createElement('button');
      go.type = 'button';
      go.className = 'btn primary';
      go.textContent = L.import;
      go.addEventListener('click', function () {
        if (area.value.trim() === '') return;
        ed.Css.clear();
        ed.setComponents(area.value);
        ed.Modal.close();
        history();
      });
      box.appendChild(area);
      box.appendChild(go);
      ed.Modal.open({ title: L.import, content: box });
    },
  });
  editor.Panels.addButton('options', { id: 'hyper-import', className: 'fa fa-download', command: 'hyper-import', attributes: { title: L.import } });

  /* ---- The files of the site, opened from the editor ------------------------------------------------------------ */

  // The library opens as a dialog to look through, upload to and tidy. What is chosen in it is not used here.
  editor.Panels.addButton('options', {
    id: 'hyper-files',
    className: 'fa fa-folder-open',
    togglable: false,
    command: function () {
      if (!window.HyperMedia) { toast('bad', L.libraryMissing); return; }
      window.HyperMedia.pick({ accept: 'any', multiple: true, title: L.files });
    },
    attributes: { title: L.files },
  });

  /* ---- Styling by class instead of by element ------------------------------------------------------------------- */

  // The editor styles the element that is selected. With this on, the style goes to the classes of the element, so every
  // element with the same class changes with it.
  function byClass(ed, on) {
    ed.Selectors.setComponentFirst(!on);
    ed.trigger('component:toggled');
  }
  editor.Commands.add('hyper-class-mode', { run: function (ed) { byClass(ed, true); }, stop: function (ed) { byClass(ed, false); } });
  editor.Panels.addButton('options', { id: 'hyper-class-mode', className: 'fa fa-tags', command: 'hyper-class-mode', attributes: { title: L.classMode } });

  /* ---- Save --------------------------------------------------------------------------------------------------- */

  var saveButton = document.getElementById('editor-save');
  function save() {
    if (saveButton.disabled) return;
    saveButton.disabled = true;
    saveButton.classList.add('htmx-request');

    // What the editor draws only to help the person, such as an empty-block hint, is marked, and is left out.
    var doc = new DOMParser().parseFromString(editor.getHtml(), 'text/html');
    doc.querySelectorAll('[data-no-export]').forEach(function (el) { el.parentNode.removeChild(el); });

    var body = new FormData();
    body.append('html', doc.documentElement.outerHTML);
    body.append('css', editor.getCss());
    body.append('project', JSON.stringify(editor.getProjectData()));
    body.append(data.csrf.name, data.csrf.hash);

    var headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    headers[meta('csrf-header')] = meta('csrf-token');

    fetch(data.save, { method: 'POST', headers: headers, body: body, credentials: 'same-origin' })
      .then(function (response) { return response.json(); })
      .then(function (answer) {
        if (answer.success) {
          changed = false;
          history();
          toast('ok', answer.success);
        } else {
          toast('bad', answer.error || L.saveFailed);
        }
      })
      .catch(function () { toast('bad', L.saveFailed); })
      .then(function () {
        saveButton.disabled = false;
        saveButton.classList.remove('htmx-request');
      });
  }
  saveButton.addEventListener('click', save);
  document.addEventListener('keydown', function (event) {
    if ((event.ctrlKey || event.metaKey) && event.key === 's') { event.preventDefault(); save(); }
  });

  history();
  window.hyperEditor = editor;
})();
