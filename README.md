# __TomAtom/JoditBundle__

### __Symfony__ form type with the [Jodit](https://xdsoft.net/jodit/) rich text editor, its own file browser and uploads

* `JoditType`: a textarea edited by Jodit (in plain forms and in [EasyAdmin](https://github.com/EasyCorp/EasyAdminBundle))
* uploads (image and file buttons, drag & drop, paste) and the Jodit __file browser__ (choose, upload, rename, move,
  delete, create folders, crop and resize images) through a connector of the bundle, with no
  CKFinder or other licensed product
* named presets of the Jodit options in the configuration, light/dark theme following the page
  (EasyAdmin, Bootstrap)
* Jodit (MIT) is bundled in `public/jodit`, nothing is loaded from a CDN

#### Dependencies:

* PHP >= 8.1, Symfony 6.4, 7.4 or 8 (FrameworkBundle, SecurityBundle, TwigBundle, Form)
* `ext-gd` for downscaling uploaded images, thumbnails, cropping and resizing (optional), `ext-exif` for the orientation
  of photos (optional)

### Installation:

```shell
composer require tomatom/jodit-bundle
```

Symfony Flex registers the bundle, otherwise add it to `config/bundles.php`:

```php
TomAtom\JoditBundle\TomAtomJoditBundle::class => ['all' => true],
```

Import the route of the file browser connector, under a path for administrators only (`access_control`):

```yaml
# config/routes/tom_atom_jodit.yaml
tom_atom_jodit:
    resource: '@TomAtomJoditBundle/config/routes.php'
    prefix: /admin
```

Install the assets (Composer does it after each install/update with the standard Symfony scripts):

```shell
php bin/console assets:install
```

### Configuration:

Everything is optional, these are the defaults:

```yaml
# config/packages/tom_atom_jodit.yaml
tom_atom_jodit:
    # Named presets of Jodit options (https://xdsoft.net/jodit/docs/), a field chooses one by its "config" option
    configs: {}
        # simple:
        #     buttons: [bold, italic, underline, '|', link, unlink, '|', browseServer]
        #     minHeight: 150
    # The preset of the fields without the "config" option (none = the defaults of the bundle)
    default_config: null
    # The fields add the styles and scripts of the editor (once per page); false = call {{ jodit_assets() }} yourself
    include_assets: true
    # Look of the dark theme: "dark" of Jodit (gray) or "darker" (black, the colors of the dark scheme of EasyAdmin)
    dark_theme: dark
    file_browser:
        enabled: true
        root: '%kernel.project_dir%/public/uploads/jodit'
        base_url: '/uploads/jodit/'
        # Only users granted this role (or another isGranted attribute) upload and browse files
        role: ROLE_ADMIN
        # Maximum size of an uploaded file in bytes or with K, M or G (not "MB"), 0 = only the limits of PHP
        # (upload_max_filesize, post_max_size)
        max_file_size: 32M
        # Default: images, documents, archives, audio and video. Scripts, HTML, SVG, XML and the like
        # are never allowed (an error is reported if configured).
        allowed_extensions: [jpg, jpeg, png, gif, webp, avif, bmp, tif, tiff, pdf, doc, docx, ...]
        images:
            max_width: 1600       # larger uploaded images are downscaled, 0 = no limit
            max_height: 1200
            quality: 80           # JPEG, WebP and AVIF
            thumbnail_size: 200   # thumbnails of the file browser
        permissions:
            upload: true
            remove: true
            rename: true
            move: true
            create_folder: true
            edit_images: true     # crop and resize
```

### Usage:

```php
use TomAtom\JoditBundle\Form\Type\JoditType;

$builder
    ->add('body', JoditType::class)
    ->add('perex', JoditType::class, [
        'config' => 'simple',                       // a preset from the configuration
        'jodit_options' => ['minHeight' => 120],    // options of this field, merged into the preset
        'file_browser' => false,                    // no uploads and file browser in this field
    ]);
```

* the form theme of the bundle (`@TomAtomJodit/form/jodit_widget.html.twig`) is added to `twig.form_themes`
  automatically, it renders the textarea and, once per page, the styles and scripts of the editor (a page whose only
  Jodit fields are in the prototype of a collection, e.g. an empty one, gets them before `</body>`)
* options are merged recursively: objects (e.g. `controls`) are merged, lists (e.g. `buttons`) are replaced
* the defaults offer the functions of the full CKEditor 4 toolbar; the `browseServer` button opens the file browser
  and inserts the chosen files (images as images, other files as links, around the selected text if any)
* the editor follows the language of the page (`<html lang>`, the locale of the request) and its light or dark theme
  (see [Themes](#themes)); `theme: default` or `theme: dark` in the options fixes it
* empty editors save an empty string (not `<p><br></p>`), the changes made in the HTML source view are saved too
* a required empty field shows the message in the editor (the textarea itself is hidden)

#### EasyAdmin

EasyAdmin renders its forms only with the themes of the CRUD (`form_theme ... only`), add the theme of the bundle there:

```php
public function configureCrud(Crud $crud): Crud
{
    return $crud->addFormTheme('@TomAtomJodit/form/jodit_widget.html.twig');
}

public function configureFields(string $pageName): iterable
{
    yield TextareaField::new('body')->setFormType(JoditType::class);
}
```

(`addFormTheme()` in the `DashboardController` applies to all CRUD controllers, unless one of them calls
`setFormThemes()`, which replaces the list.) The warning about unsaved changes of EasyAdmin works as usual: it is not
shown just because Jodit normalized the HTML when it started.

#### Assets and JavaScript

With `include_assets: false`, add the assets to your layout (it prints them only once per page):

```twig
{{ jodit_assets() }}
```

`public/js/jodit-field.js` starts an editor for every `textarea[data-jodit]`, also for fields added later (form
collections, AJAX, pages of [Turbo Drive](https://turbo.hotwired.dev/)), and destroys the editors of removed fields
(before Turbo caches a page too). Events on the textarea (they bubble):

```js
document.addEventListener('jodit:before-init', (e) => {
    e.detail.options.minHeight = 400;           // the options of the editor, they may be changed
});
document.addEventListener('jodit:init', (e) => {
    console.log(e.detail.editor);               // the Jodit instance
});
```

`window.TomAtomJodit.editors` are the started editors, `window.TomAtomJodit.init(element)` starts the editors inside
the element.

### Themes:

The editor has the light theme on light pages and the dark theme on dark pages: EasyAdmin (`body.ea-dark-scheme`),
Bootstrap (`data-bs-theme="dark"` of `<body>` or `<html>`). It switches with the page.

* `dark_theme: darker` makes the dark theme black with the colors of the dark scheme of EasyAdmin, instead of the gray of
  Jodit (`public/css/jodit-darker.css`, added by `jodit_assets()` after the styles of Jodit)
* both themes take their colors from CSS variables, redefine them in the CSS of your app to change them, e.g. the dark
  theme (with the `html` in the selector to override `jodit-darker.css` too):

```css
html .jodit_theme_dark,
html .jodit-dialog_theme_dark {
    --jd-dark-toolbar-color: #222;          /* toolbar and status bar */
    --jd-dark-background-color: #222;       /* editor, popups */
    --jd-dark-icon-color: #fff;
    --jd-dark-text-color: #fff;
    --jd-color-border: #525252;
}
```

  The variables are listed in `public/jodit/jodit.min.css` (`:root`, `--jd-dark-*` for the dark theme) and in
  `public/css/jodit-darker.css`. The editable area of the default iframe mode is styled by the `iframeStyle` option.

### File browser and security:

* the connector (`POST /admin/jodit/connector`) answers only users granted `file_browser.role` with the CSRF token of
  the form field (`X-CSRF-Token` header); fields rendered for other users have no uploads and no file browser
* everything happens inside `root`: `..` cannot leave it, symbolic links pointing outside are ignored, hidden entries
  (`.htaccess`, `_thumbs`) and names unsafe in HTML or URLs are neither listed nor accessible
* names of uploaded files and new folders are made safe ("Žluťoučký kůň.JPG" is "zlutoucky-kun.jpg",
  "x.php.jpg" is "x-php.jpg"), existing files are never overwritten by uploads ("-1", "-2" is added), the extension
  of a file cannot be changed by renaming
* uploaded images must be valid images of an allowed type (the extension follows the detected type), other files must
  not contain HTML (the check of CKFinder), only the allowed extensions are accepted
* uploaded JPEG photos are published without their metadata (EXIF, XMP, IPTC: the location where they were taken, the
  camera…): GD saves them again (with `quality`, the EXIF orientation applied, no color profile), JPEG images
  without metadata are kept as they are; without GD, photos keep their metadata
* thumbnails are in a `_thumbs` folder in each folder, they are made when the file browser lists the folder (only of
  images larger than `thumbnail_size`, the smaller ones are shown themselves)
* GD needs about 5 bytes per pixel of an image within `memory_limit` (a 12 Mpx photo of a phone about 65 MB, 24 Mpx
  about 125 MB); a larger uploaded image is rejected with a message, raise `memory_limit` for large photos
* configure your web server not to run scripts in the upload directory anyway
* iframes in the content (embedded maps, videos) are kept without `sandbox`, so that they work on the website; Jodit
  removes their `srcdoc` and `javascript:` URLs. `cleanHTML: {sandboxIframesInContent: true}` in the options adds
  `sandbox=""` to them (except YouTube and Vimeo videos), it is saved with the content
* the editor is not a sanitizer: sanitize HTML from users you do not trust on the server (e.g. with
  `symfony/html-sanitizer`)

#### Migration from CKEditor + CKFinder

Point the file browser to the files of CKFinder, so that the links in the content keep working:

```yaml
tom_atom_jodit:
    file_browser:
        root: '%kernel.project_dir%/public/ckfinder/userfiles/files'
        base_url: '/ckfinder/userfiles/files/'
```

### Content Security Policy:

* the editor loads nothing from a CDN, it needs `script-src 'self'`, `style-src 'self' 'unsafe-inline'` (the editor
  and the formatting of the content use inline styles), `img-src 'self' data:` and `connect-src 'self'` (uploads and
  the file browser)
* videos inserted by the editor are embedded from YouTube and Vimeo: allow them in `frame-src` (together with other
  embeds you use, e.g. maps)

### Translations:

The messages of the connector are in the `TomAtomJoditBundle` domain (`cs`, `en`), the editor uses the languages of
Jodit.

### Tests:

```shell
composer install
vendor/bin/phpunit
```

### License:

MIT, see `LICENSE`. Jodit is MIT licensed too (`public/jodit/LICENSE.txt`).
