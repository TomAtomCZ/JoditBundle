/**
 * Jodit rich text editor (https://xdsoft.net/jodit/) of the TomAtom\JoditBundle\Form\Type\JoditType fields: every
 * textarea[data-jodit] of the page, also those added later (e.g. items of form collections, pages of Turbo Drive).
 * Editors of removed fields are destroyed.
 *
 * data-jodit: {"options": {Jodit options of the field}, "locale": "cs", "fileBrowser": {"url", "csrfToken"} or null}
 *
 * The defaults offer the functions of the full CKEditor 4 toolbar. With the file browser (users with its role), files
 * are uploaded by the image and file buttons, by drag & drop and paste, and the "Browse server" button inserts files
 * chosen on the server. Plain JavaScript, Jodit is the only dependency.
 *
 * Events (on the textarea, they bubble):
 *  - "jodit:before-init", detail.options: the options of the editor, they may be changed
 *  - "jodit:init", detail.editor: the started editor
 * window.TomAtomJodit.init(element) starts the editors of the fields inside the element (it is done automatically).
 */
(function () {
    'use strict';

    if (window.TomAtomJodit) {
        return;
    }

    const
        editors = [],
        initialized = new WeakSet(),
        // Editors with the light or dark theme of the page (the "theme" option is "auto" or not set)
        autoTheme = new WeakSet(),
        // Value of each field right after its editor started, see below
        startValues = new WeakMap(),
        // Only empty paragraphs, e.g. "<p><br></p>"
        emptyContent = /^(\s|<p>(\s|<br\s*\/?>)*<\/p>)*$/i,
        // Texts missing in the languages of Jodit
        translations = {
            cs_cz: {
                'Paragraph': 'Odstavec',
                'Normal (DIV)': 'Normální (DIV)',
                'Browse server': 'Vybrat na serveru'
            }
        };

    window.TomAtomJodit = {
        editors: editors,
        init: initEditors
    };

    // Forms which warn about unsaved changes (e.g. DirtyForm of EasyAdmin) watch "change" and "input" events. Jodit
    // normalizes the HTML when it starts (e.g. "&iacute;" to "í") and fires "change", so the warning would appear even
    // if nothing was edited. These events are stopped (in the capture phase) while the value is the starting one, until
    // it is edited: then all of them pass, also when the value is returned to the starting one.
    ['change', 'input'].forEach(function (type) {
        document.addEventListener(type, function (e) {
            if (!startValues.has(e.target)) {
                return;
            }
            if (e.target.value === startValues.get(e.target)) {
                e.stopPropagation();
            } else {
                startValues.delete(e.target);
            }
        }, true);
    });

    // Changes in the HTML source view get to the textarea with a delay, they would be lost (or a required field would
    // be found empty) by saving right away. They are taken before the form is validated: on a click on a submit button
    // (pressing Enter in a field clicks it too; it may be outside the form, e.g. in EasyAdmin), and on submit.
    // Then the editors of invalid (e.g. empty required) fields are marked: the textarea is hidden and EasyAdmin
    // checks the fields itself, without the "invalid" events of the browser.
    document.addEventListener('click', function (e) {
        const button = e.target instanceof Element
            ? e.target.closest('button[type="submit"], button:not([type]), input[type="submit"]')
            : null;
        if (button && button.form) {
            applySourceViews(button.form);
            if (!button.formNoValidate && !button.form.noValidate) {
                editors.forEach(function (editor) {
                    if (!editor.isInDestruct && button.form.contains(editor.element) && !editor.element.disabled
                        && !editor.element.validity.valid) {
                        markInvalid(editor, false);
                    }
                });
            }
        }
    }, true);
    document.addEventListener('submit', function (e) {
        applySourceViews(e.target);
    }, true);

    function applySourceViews(form) {
        editors.forEach(function (editor) {
            if (!editor.isInDestruct && form.contains(editor.element) && editor.getRealMode() !== Jodit.constants.MODE_WYSIWYG) {
                editor.setMode(Jodit.constants.MODE_WYSIWYG);
            }
        });
    }

    // Turbo keeps a copy of the page to show it again (e.g. by the back button): the copy gets the plain fields, their
    // editors start again when it is shown
    document.addEventListener('turbo:before-cache', function () {
        for (let i = editors.length - 1; i >= 0; i--) {
            destroyEditor(i);
        }
    });

    onReady(function () {
        if (typeof Jodit === 'undefined') {
            console.error('The Jodit editor is not loaded, rich text fields are edited as plain text.');
            return;
        }

        initEditors(document);

        // The color scheme of the page may be switched without a reload
        let themedBody = null;
        const themeObserver = new MutationObserver(function () {
            editors.forEach(applyTheme);
        });
        const watchTheme = function () {
            if (themedBody !== document.body) {
                themedBody = document.body;
                themeObserver.disconnect();
                [document.documentElement, document.body].forEach(function (element) {
                    themeObserver.observe(element, {attributes: true, attributeFilter: ['class', 'data-bs-theme']});
                });
            }
        };
        watchTheme();

        // Fields added later (form collections, forms loaded by AJAX) and removed. The whole document is observed:
        // Turbo replaces the body by the one of the next page.
        new MutationObserver(function (mutations) {
            if (mutations.some(function (mutation) {
                return mutation.removedNodes.length > 0;
            })) {
                destroyDetachedEditors();
            }
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    if (node.nodeType === Node.ELEMENT_NODE && node.isConnected
                        && (node.matches('textarea[data-jodit]') || node.querySelector('textarea[data-jodit]'))) {
                        initEditors(node.matches('textarea[data-jodit]') ? node.parentNode : node);
                    }
                });
            });
            watchTheme();
        }).observe(document.documentElement, {childList: true, subtree: true});
    });

    function onReady(callback) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback);
        } else {
            callback();
        }
    }

    function initEditors(root) {
        // Not in the copy of the page Turbo shows until the page is loaded, it is replaced soon
        if (typeof Jodit === 'undefined' || !root || !root.querySelectorAll
            || document.documentElement.hasAttribute('data-turbo-preview')) {
            return;
        }
        root.querySelectorAll('textarea[data-jodit]').forEach(function (textarea) {
            if (!initialized.has(textarea)) {
                initialized.add(textarea);
                try {
                    editors.push(createEditor(textarea));
                } catch (e) {
                    console.error('The Jodit editor of the field ' + textarea.name + ' cannot start', e);
                }
            }
        });
    }

    /**
     * Editors of fields removed from the page (items of collections, the body replaced by Turbo): their listeners and
     * memory are released, a field added again gets a new editor
     */
    function destroyDetachedEditors() {
        for (let i = editors.length - 1; i >= 0; i--) {
            if (!editors[i].element.isConnected) {
                destroyEditor(i);
            }
        }
    }

    function destroyEditor(index) {
        const editor = editors.splice(index, 1)[0];
        initialized.delete(editor.element);
        try {
            editor.destruct();
        } catch (e) {
            console.error('The Jodit editor of the field ' + editor.element.name + ' cannot be destroyed', e);
        }
    }

    /**
     * Dark theme on dark pages: EasyAdmin (body.ea-dark-scheme or body.ea-light-scheme) and Bootstrap
     * (data-bs-theme="dark" of the body or the html element)
     */
    function pageTheme() {
        const body = document.body;
        if (body.classList.contains('ea-dark-scheme') || body.classList.contains('ea-light-scheme')) {
            return body.classList.contains('ea-dark-scheme') ? 'dark' : 'default';
        }
        const bootstrapTheme = body.getAttribute('data-bs-theme') || document.documentElement.getAttribute('data-bs-theme');

        return bootstrapTheme === 'dark' ? 'dark' : 'default';
    }

    /**
     * Light or dark toolbar as the page, the content stays black on white
     */
    function applyTheme(editor) {
        const theme = pageTheme();
        if (editor.isInDestruct || !autoTheme.has(editor) || editor.o.theme === theme) {
            return;
        }
        // Popups and dialogs take the theme from the options when they open
        editor.o.theme = theme;
        editor.container.classList.remove('jodit_theme_default', 'jodit_theme_dark');
        editor.container.classList.add('jodit_theme_' + theme);
    }

    function createEditor(textarea) {
        let settings = {};
        try {
            settings = JSON.parse(textarea.getAttribute('data-jodit') || '{}') || {};
        } catch (e) {
            console.error('Invalid data-jodit of the field ' + textarea.name, e);
        }

        const
            fieldOptions = isPlainObject(settings.options) ? settings.options : {},
            fileBrowser = settings.fileBrowser && settings.fileBrowser.url ? settings.fileBrowser : null,
            language = fieldOptions.language || resolveLanguage(settings.locale || document.documentElement.lang),
            followsTheme = !fieldOptions.theme || fieldOptions.theme === 'auto';

        addHeadingTranslations(language);

        let editor = null;
        let options = merge(defaultOptions(language, fileBrowser, function () {
            return editor;
        }), fieldOptions);
        if (followsTheme) {
            options.theme = pageTheme();
        }
        if (!fileBrowser && Array.isArray(options.buttons)) {
            options.buttons = options.buttons.filter(function (button) {
                return button !== 'browseServer';
            });
        }

        const beforeInit = new CustomEvent('jodit:before-init', {bubbles: true, detail: {options: options}});
        textarea.dispatchEvent(beforeInit);
        options = beforeInit.detail.options;

        editor = Jodit.make(textarea, options);
        if (followsTheme) {
            autoTheme.add(editor);
        }

        // Jodit has already put the normalized content to the textarea
        startValues.set(textarea, textarea.value);
        watchValidity(editor, textarea);
        textarea.dispatchEvent(new CustomEvent('jodit:init', {bubbles: true, detail: {editor: editor}}));

        return editor;
    }

    /**
     * @param {function(): ?Jodit} getEditor The editor, once it is created
     */
    function defaultOptions(language, fileBrowser, getEditor) {
        const videoToolbar = Jodit.atom(Jodit.defaultOptions.popup.iframe.map(function (button) {
            return button && button.name === 'replace'
                ? Object.assign({}, button, {popup: withoutVideoUpload(button.popup)})
                : button;
        }));

        return {
            language: language,
            i18n: translations,
            // The content is edited in an iframe: neither the styles nor the dark scheme of the page apply to it
            iframe: true,
            iframeStyle: Jodit.defaultOptions.iframeStyle
                + 'html,body{background:#fff;color:#333}body{font-family:sans-serif,Arial,Verdana,"Trebuchet MS"}',
            minHeight: 300,
            toolbarAdaptive: false,
            showPlaceholder: false,
            // Plain textarea for the HTML source and no beautifier: nothing is downloaded from a CDN
            sourceEditor: 'area',
            beautifyHTML: false,
            // Jodit removes iframes (denyTags) and adds sandbox="" to those it keeps, except YouTube and Vimeo videos:
            // it would be saved, embedded maps and the like would stop working on the website. Iframes are kept as
            // they are; Jodit still removes their srcdoc and javascript: URLs (safeJavaScriptLink), so they cannot run
            // scripts on the domain of the administration.
            cleanHTML: {
                denyTags: 'script,object,embed',
                sandboxIframesInContent: false,
                // Keep the content as it is, e.g. icons <i class="fa fa-phone"></i> and bookmarks <a name="…"></a>
                removeEmptyElements: false,
                replaceOldTags: false
            },
            // Spell checking of the browser
            spellcheck: true,
            events: {
                // An empty editor has an empty paragraph, the field must stay empty
                afterGetValueFromEditor: function (data) {
                    if (emptyContent.test(data.value)) {
                        data.value = '';
                    }
                }
            },
            controls: {
                // Heading 1 - 6 (Jodit offers only 1 - 4) and Normal (DIV), as CKEditor
                paragraph: {
                    list: {
                        p: 'Paragraph',
                        h1: 'Heading 1',
                        h2: 'Heading 2',
                        h3: 'Heading 3',
                        h4: 'Heading 4',
                        h5: 'Heading 5',
                        h6: 'Heading 6',
                        blockquote: 'Quote',
                        pre: 'Code',
                        div: 'Normal (DIV)'
                    }
                },
                video: {
                    popup: withoutVideoUpload(Jodit.defaultOptions.controls.video.popup)
                },
                // Files chosen in the file browser: images are inserted, other files as links ("filebrowser" is
                // the toolbar of the file browser in Jodit)
                browseServer: {
                    icon: 'folder',
                    tooltip: 'Browse server',
                    exec: openFileBrowser
                }
            },
            popup: {
                // Toolbar of a selected video, its "Replace" opens the same tabs as the video button
                jodit: videoToolbar,
                iframe: videoToolbar,
                'jodit-media': videoToolbar
            },
            // Insert images in their natural size
            imageDefaultWidth: null,
            // YouTube and Vimeo by a link, other embeds (iframes) by their code
            video: {
                defaultWidth: 640,
                defaultHeight: 480
            },
            uploader: fileBrowser ? uploaderOptions(fileBrowser) : {url: '', insertImageAsBase64URI: false},
            filebrowser: fileBrowser ? fileBrowserOptions(fileBrowser, getEditor) : {},
            buttons: [
                'source', '|', 'preview', 'print', '|',
                'cut', 'copy', 'paste', '|', 'undo', 'redo', '|',
                'find', 'selectall', 'spellcheck', '\n',
                'bold', 'italic', 'underline', 'strikethrough', 'subscript', 'superscript', '|', 'eraser', '|',
                'ol', 'ul', '|', 'outdent', 'indent', '|', 'left', 'center', 'right', 'justify', '|',
                'link', 'unlink', '|',
                'image', 'browseServer', 'file', 'video', 'table', 'hr', 'symbols', '\n',
                'paragraph', 'font', 'fontsize', 'brush', '|', 'fullsize', 'about'
            ]
        };
    }

    function fileBrowserOptions(fileBrowser, getEditor) {
        return {
            ajax: {
                url: fileBrowser.url,
                headers: {'X-CSRF-Token': fileBrowser.csrfToken}
            },
            // The file browser opens the last folder: when it does not exist anymore (removed or renamed meanwhile,
            // the connector answers code 404), it goes to the root folder instead of staying empty
            isSuccess: function (response) {
                const editor = getEditor();
                if (!response.success && response.data && response.data.code === 404 && editor
                    && editor.filebrowser.state.currentPath !== '') {
                    editor.filebrowser.state.currentPath = '';
                }

                return response.success;
            }
        };
    }

    /**
     * Uploads to the connector of the bundle (drag & drop, paste, the "Upload" tabs and the file browser)
     */
    function uploaderOptions(fileBrowser) {
        return {
            url: fileBrowser.url,
            headers: {'X-CSRF-Token': fileBrowser.csrfToken},
            data: {action: 'fileUpload'},
            format: 'json',
            insertImageAsBase64URI: false,
            process: function (resp) {
                const data = resp.data || {},
                    jodit = this.j || this.jodit;
                // Some files were not uploaded
                if (data.messages && data.messages.length && jodit && jodit.message) {
                    jodit.message.error(data.messages.join(' '), 8000);
                }

                return {
                    files: data.files || [],
                    isImages: data.isImages || [],
                    baseurl: data.baseurl || '',
                    path: data.path || '',
                    messages: data.messages || [],
                    code: data.code
                };
            },
            // Text of a link to an uploaded file
            getDisplayName: function (baseurl, file) {
                return file;
            }
        };
    }

    /**
     * The video tabs (the video button and "Replace" of a selected video) would start with a video file upload, they
     * offer only the link (YouTube, Vimeo) and the embed code
     */
    function withoutVideoUpload(popup) {
        return function (jodit) {
            const uploader = jodit.o.uploader,
                showTab = uploader.showTabInFileSelector;
            uploader.showTabInFileSelector = false;
            try {
                return popup.apply(this, arguments);
            } finally {
                uploader.showTabInFileSelector = showTab;
            }
        };
    }

    /**
     * The file browser of Jodit: the chosen images are inserted, the other files as links (around the selected text,
     * if any)
     */
    function openFileBrowser(editor) {
        // The place to insert the files to, the file browser takes the focus
        const range = editor.s.isInsideArea ? editor.s.range.cloneRange() : null;

        editor.filebrowser.open(function (data) {
            insertFiles(editor, range, (data.files || []).map(function (url, i) {
                return {
                    url: (data.baseurl || '') + url,
                    name: fileName(url),
                    isImage: !!(data.isImages && data.isImages[i])
                };
            }));
        });
    }

    function insertFiles(editor, range, files) {
        if (range) {
            editor.s.selectRange(range);
        } else {
            editor.s.focus();
        }

        // A link to a single file from the selected text
        if (files.length === 1 && !files[0].isImage && !editor.s.isCollapsed()) {
            editor.s.wrapInTag('a').forEach(function (link) {
                link.setAttribute('href', files[0].url);
            });
            editor.synchronizeValues();
            return;
        }

        files.forEach(function (file) {
            if (file.isImage) {
                editor.s.insertImage(file.url, null, editor.o.imageDefaultWidth);
            } else {
                const link = editor.createInside.element('a');
                link.setAttribute('href', file.url);
                link.textContent = file.name;
                editor.s.insertNode(link);
            }
        });
    }

    /**
     * The textarea is hidden, the browser cannot show the message of a required field: the editor shows it
     */
    function watchValidity(editor, textarea) {
        textarea.addEventListener('invalid', function () {
            markInvalid(editor, true);
        });
        editor.events.on('change', function () {
            editor.container.classList.remove('jodit-field_invalid');
        });
    }

    function markInvalid(editor, scroll) {
        editor.container.classList.add('jodit-field_invalid');
        if (scroll) {
            editor.container.scrollIntoView({block: 'center', behavior: 'smooth'});
        }
        if (editor.message) {
            editor.message.error(editor.element.validationMessage || 'Required', 5000);
        }
    }

    /**
     * Jodit translates only Heading 1 - 4, Heading 5 and 6 are made from "Heading 1" of the language
     */
    function addHeadingTranslations(language) {
        const headingOne = (Jodit.lang[language] || {})['Heading 1'];
        if (typeof headingOne === 'string' && headingOne.indexOf('1') !== -1) {
            translations[language] = translations[language] || {};
            ['5', '6'].forEach(function (level) {
                translations[language]['Heading ' + level] = translations[language]['Heading ' + level] || headingOne.replace('1', level);
            });
        }
    }

    function fileName(url) {
        const name = String(url).split('?')[0].split('/').pop();
        try {
            return decodeURIComponent(name);
        } catch (e) {
            return name;
        }
    }

    /**
     * Maps the locale (e.g. "cs") to a Jodit language key (e.g. "cs_cz")
     */
    function resolveLanguage(locale) {
        const languages = Jodit.lang || {},
            normalized = String(locale || '').toLowerCase().replace('-', '_'),
            short = normalized.split('_')[0];

        if (normalized && languages[normalized]) {
            return normalized;
        }
        if (short && languages[short]) {
            return short;
        }
        const match = short ? Object.keys(languages).filter(function (key) {
            return key.indexOf(short + '_') === 0;
        })[0] : null;

        return match || 'en';
    }

    function isPlainObject(value) {
        if (Object.prototype.toString.call(value) !== '[object Object]') {
            return false;
        }
        const prototype = Object.getPrototypeOf(value);

        return prototype === Object.prototype || prototype === null;
    }

    /**
     * Objects are merged recursively, other values (lists, e.g. "buttons") are replaced
     */
    function merge(target, source) {
        Object.keys(source).forEach(function (key) {
            target[key] = isPlainObject(source[key]) && isPlainObject(target[key])
                ? merge(Object.assign({}, target[key]), source[key])
                : source[key];
        });

        return target;
    }
})();
