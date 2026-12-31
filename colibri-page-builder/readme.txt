=== Colibri Page Builder  ===

Contributors: ExtendThemes
Tags: page builder, drag-and-drop, landing page, visual editor, website builder
Stable tag: 1.0.432
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.en.html

Drag and drop page builder for the ColibriWP theme and its child themes.

== Description ==

Colibri Page Builder adds drag and drop page builder functionality to the ColibriWP theme.

== External services ==

This plugin connects to the external services listed below. None of them needs an account. Every request made from the server carries the standard WordPress HTTP user agent (the WordPress version and the site URL) and the server's IP address; requests made from the browser carry the visitor's IP address and browser user agent, as any web request does.

**ColibriWP demo sites catalogue (app.colibriwp.com)**

Used to show the list of demo sites that can be imported from the plugin's demo import screen. Only when an administrator opens the Demo Sites screen (or starts an import) and the stored list is older than 24 hours, the plugin requests https://app.colibriwp.com/api/project/demo-sites?edition=free and saves the answer in the database. No other data is sent, and no request is made from other admin pages.

When an administrator imports a demo site, the demo files (content, widgets and Customizer settings) are downloaded from ColibriWP's storage on Amazon S3 (colibri-demo-sites.s3.us-west-2.amazonaws.com), the images used by the demo are downloaded into the Media Library, and the plugins that the demo needs are installed from WordPress.org. The demo screen shows preview images from static.colibriwp.com, and the "Preview" link opens the demo on colibriwp-work.colibriwp.com. Nothing is sent besides the requests for these files.

While a demo is imported, the images it uses are copied into the Media Library: the demo's own images from colibriwp-work.colibriwp.com, and the images that the demo's pages and styles take from content.colibriwp.com and static.colibriwp.com. The imported pages and styles then use the local copies, so the site's visitors do not load these images from those servers. The images are downloaded by the server, during the import only, and nothing is sent besides the image requests. Only if an image cannot be copied (for example when its download fails) does it keep its original address (it is then listed in the import log); until it is replaced, the pages that show it load it from colibriwp-work.colibriwp.com, content.colibriwp.com or static.colibriwp.com in the visitor's browser, which sends the visitor's IP address and browser user agent to that server, as any image request does.

**ColibriWP content service (content.colibriwp.com)**

Used for the section library of the Colibri editor and for the images of predesigned sections. When the editor loads its section library, the browser requests the library data from content.colibriwp.com together with the plugin version; the preview images of the sections in the library are loaded from content.colibriwp.com. When a predesigned section or a theme's starter content that uses ColibriWP images is added to the site, the plugin downloads those images from content.colibriwp.com and saves them in the Media Library. No other data is sent.

**ColibriWP default content (colibriwp.com/defaults/)**

Only used when the active theme enables it (through the colibri_page_builder/remote_import_slug filter). When the theme's front page design is imported, the plugin requests the default content for that design from colibriwp.com/defaults/, sending the theme's import slug, the front page design and the identifier of the requested content. No other data is sent.

These services, including the demo files stored on Amazon S3, are provided by ColibriWP (Extend Studio): [Terms of Use](https://colibriwp.com/terms-of-use/), [Privacy Policy](https://colibriwp.com/privacy-policy/).

**Google Fonts (fonts.googleapis.com, fonts.gstatic.com)**

On the public site, nothing is loaded from Google Fonts by default: the fonts chosen in the editor are served from the site's own server, from the uploads folder (`wp-content/uploads/fonts/colibri-page-builder/`, or `wp-content/uploads/colibri-google-fonts-cache/` on WordPress versions without the font API added in 6.5), and visitors' browsers do not contact Google. This applies to new sites and to sites updated from an earlier version. To get these files, the site's server downloads the font stylesheet from fonts.googleapis.com and the font files from fonts.gstatic.com, sending only the font family names and weights, the server's IP address and a browser user agent string (needed to receive WOFF2 files; it does not contain the site URL). This happens in the background (WP-Cron): when an administrator saves the design in the editor, imports a demo site, or downloads the theme's design from the theme's start screen, and otherwise starting with the first page view after the plugin is installed or updated; a font that has not been copied yet is downloaded by the server the first time a page that uses it is viewed. If a font cannot be copied (for example when the uploads folder is not writable), the pages show the fallback fonts of the design instead, nothing is requested from Google in the visitors' browsers, and administrators see a notice with a "Try again" button.

Visitors' browsers load the fonts from fonts.googleapis.com and fonts.gstatic.com only if an administrator turns on "Load fonts from Google" in the editor (Google Fonts panel). This option is off by default; when it is on, Google receives each visitor's IP address and browser user agent.

In the admin area, while an administrator designs the site: the editor's font picker loads the fonts it lists from Google Fonts so they can be previewed while fonts are chosen, and in the Customizer preview the fonts used by the site's design are loaded from Google Fonts by the editor's font loader (the site's own font stylesheet in the preview follows the public site: local, unless "Load fonts from Google" is on). These requests are made by the administrator's browser and send the administrator's IP address and browser user agent to Google; they are not made for the site's visitors. The fonts of the editor interface itself (Roboto and Material Icons, used by the Customizer controls and the Customizer preview) are included in the plugin and loaded from the site, not from Google.

Google Fonts is provided by Google: [Terms of Service](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy), [Google Fonts privacy FAQ](https://developers.google.com/fonts/faq/privacy).

**YouTube (www.youtube.com, www.youtube-nocookie.com, img.youtube.com)**

Used only on the pages where a YouTube video was added. When a section or the hero has a video background with a YouTube video, the visitor's browser loads the YouTube IFrame Player API (https://www.youtube.com/iframe_api) and the video player from youtube.com as soon as the page is viewed (the same happens in the Customizer preview while an administrator edits such a section). When a visitor opens a YouTube video in the lightbox (popup), the player is loaded from www.youtube-nocookie.com, and the YouTube IFrame Player API is loaded too if the lightbox shows more than one item (to move to the next item when the video ends); when the lightbox shows its thumbnails, the thumbnail of a YouTube video is loaded from img.youtube.com. YouTube receives the visitor's IP address and browser user agent. Pages without a YouTube video do not contact YouTube. YouTube is provided by Google: [Terms of Service](https://www.youtube.com/t/terms), [Privacy Policy](https://policies.google.com/privacy).

**Vimeo (player.vimeo.com)**

Used only on the pages where a Vimeo video was added, and only when a visitor opens that video in the lightbox (popup): the video player is loaded from player.vimeo.com, and the Vimeo Player API (https://player.vimeo.com/api/player.js) is loaded too if the lightbox shows more than one item (to move to the next item when the video ends). Nothing is loaded from Vimeo before the visitor opens the video. Vimeo receives the visitor's IP address and browser user agent. Vimeo: [Terms of Service](https://vimeo.com/terms), [Privacy Policy](https://vimeo.com/privacy).

**WordPress.org plugin information (api.wordpress.org)**

Used to check whether the plugins that the theme recommends (in the theme's admin page and in the Customizer) can run on the site's WordPress and PHP versions, so that only compatible plugins are offered. In the admin area only, the site's server requests https://api.wordpress.org/plugins/info/1.0/{plugin}.json for each recommended plugin, at most once a day per plugin, and keeps only the required WordPress and PHP versions from the answer. The request carries the standard WordPress HTTP user agent (the WordPress version and the site URL). WordPress.org: [Privacy Policy](https://wordpress.org/about/privacy/).

== Source Files ==

The JavaScript and CSS files in `extend-builder/assets/static/` (the editor and front-end bundles in `js/` and `css/`, `svg-icons.js` and `web-fonts.js`) are compiled with webpack from human-readable source code. The source code of these files and the build tools are available on GitHub (the PHP code is included in the plugin as is):

📂 [GitHub Repository](https://github.com/extendthemes/colibri-editor-public)

To build these files from the source:

1. Install Node.js 9.5.0 (see `.nvmrc`).
2. Run `npm install` (exact dependency versions are locked in `npm-shrinkwrap.json`).
3. Run `npm run generate-bundle`.
4. Run `npm run build -- --free`.
5. Copy the generated `dist/static/` folder to `extend-builder/assets/static/` in the plugin.

`svg-icons.js` is generated from the SVG icon sets in `build/scripts/split-svg-to-js-object/` and `web-fonts.js` is the Google Fonts list (JSON data). The third-party libraries bundled in `vendor.js` are listed with their exact versions in `package.json` and `npm-shrinkwrap.json`, and with their licenses in `third-party-licenses.txt`. fancyBox (3.5.7) is included as a distribution file; its version and source are in the file's header. `fancybox/jquery.fancybox.min.js` has a small security change; its readable source is `fancybox/jquery.fancybox.js`, next to it.

== License ==

Colibri Page Builder is licensed under the GNU General Public License v3 or later (https://www.gnu.org/licenses/gpl-3.0.en.html).

The third-party libraries, icons and images bundled with the plugin are listed, with their licenses and links to their sources, in the `third-party-licenses.txt` file in the plugin folder.

== Changelog ==

= 1.0.432 =
* Demo import: a demo site without an import file cannot be imported. Demo images are copied only from ColibriWP's hosts (now also static.colibriwp.com); an imported demo or theme design never turns on "Load fonts from Google".
* Google Fonts: the font file downloads send the same user agent as the stylesheet request, without the site URL. The copy of the fonts to the site starts when an administrator saves the design, imports a demo site or downloads the theme's design, without waiting for a page view.

= 1.0.425 =
* Security: escaping, input sanitizing, capability and nonce checks in the builder, its REST routes and the demo import; the HTML saved by the builder is filtered when it is shown.
* The builder saves and prints only the CSS its style controls generate (checked against the properties and value types the editor writes); every field saved by the builder is sanitized by type.
* Demo import: only the plugins ticked in the import popup are installed and activated; manually uploaded import files are no longer accepted.
* The contact form element lets WordPress render the form plugin's shortcode (Contact Form 7, WPForms, Forminator...), as the Shortcode block does.
* Data from remote services (the demo list, a theme's default design, Google Fonts stylesheets) is validated before it is stored; a theme's design is downloaded only when it is chosen from the theme's start screen.
* Activation sets the front page only on Colibri themes, keeps an existing homepage and offers to restore it; it no longer changes the sidebar widgets.
* Demo import: the demo list is requested only from the Demo Sites screen; demo images are copied into the Media Library; menu links work with any permalink structure; WordPress content importer 2.1.4.
* Google Fonts are served from the site by default, on new and updated sites, with no fallback to Google; loading them from Google is an opt-in ("Load fonts from Google", off by default). The Customizer's interface fonts are included in the plugin.
* No forced update checks; the PHP memory limit is raised only in the builder (on hosts with little memory, set WP_MEMORY_LIMIT).
* The default copyright text has no credit link; an existing copyright text is kept.
* The writing-hand demo image is replaced only when an administrator chooses to, from a notice.
* Demo images replaced with CC0 images; third-party licenses in third-party-licenses.txt; the editor source code is on GitHub.
* Fixes: header styles after changing a page's header, PHP warnings in two shortcodes, the photo gallery placeholders.
