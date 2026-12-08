=== Sealmark ===
Contributors: lifewealthmastery09
Tags: watermark, image watermark, copyright, ai label, media library
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add several watermarks and labels (logo, copyright, "AI-generated") to your images, with safe undo and clear explanations when something fails.

== Description ==

Sealmark stamps your logo or a line of text onto the images in your Media Library, so a copied image still shows who it belongs to.

Everything can be undone. Before an image is changed for the first time, Sealmark saves a copy of the original and checks that the copy is identical. "Remove watermark" puts that original back.

= What you can do =

* **Several watermarks at once**, for example your logo, a copyright line and an "AI-generated" label. Each one has its own position, size and visibility.
* **Ready-made labels** in one click: "AI-generated", "AI-modified", "SAMPLE" and "© {year} your site".
* **Live preview** on a sample photo or on one of your own photos, before anything is changed.
* **Automatic watermark on new uploads**, from the Media Library, the editor, the mobile app or the REST API.
* **Existing images**: add or remove watermarks for the whole library, or for the images you tick in the Media Library. A progress bar shows the count; you can pause and continue later, even after closing the page. One broken image never stops the rest.
* **Automatic text colour**: light text on dark areas, dark text on light areas, plus a shadow or outline so it stays readable.
* **Change your design at any time**: images are watermarked again from their clean originals, so they never get two watermarks.
* **Ownership details inside JPEG files**: creator, copyright notice, credit line and a link, written into the file itself.
* **Photo quality kept**: each JPEG is saved at its own original quality.
* **Never watermarked**: your site logo, your site icon, the images you use as watermark logos, and any image you mark "Never watermark this image".
* **Clear status**: a "Watermark" column in the Media Library says Watermarked, Skipped or Failed, with the reason in plain words.
* **Test it now**: one button runs every step on a test picture and shows the result.
* **Server check**: a Status tab explains, in plain words, anything on your server that could stop watermarks from working.

= Privacy =

Sealmark does not send anything to other websites, and it does not track you or your visitors. The Status tab makes one request to your own website, to check whether visitors can open the folder that keeps the safe copies of your originals.

When watermarking JPEG photos, Sealmark removes the camera details by default, because they can include the place where a photo was taken. You can keep them on the "Images and quality" tab.

= About AI labels =

The "AI-generated" and "AI-modified" labels help you tell visitors how an image was made. Sealmark does not make a website legally compliant by itself; check the rules that apply to you.

== Installation ==

1. Install Sealmark from the Plugins screen ("Add New Plugin", then search for Sealmark), or upload the plugin folder to `/wp-content/plugins/`.
2. Activate the plugin.
3. Go to **Media > Sealmark** and add your first watermark, or click one of the ready-made labels.
4. Tick **"Add to new uploads"** on the watermarks that should be added automatically.
5. To watermark images you already have, open the **Existing images** tab.

== Frequently Asked Questions ==

= I added a watermark but I don't see it on my site =

Reload the page with Ctrl+F5. Browsers and caching plugins keep old copies of images for a while. If you use a caching or image-compression plugin, clear its cache. The Media Library "Watermark" column and the Status tab's "Test it now" button show whether the watermark was added.

= Can I remove a watermark? =

Yes. Use "Remove watermark" under the image in the Media Library (list view), or "Remove watermarks from all images" on the Existing images tab. The original, saved before the first change, is put back exactly.

= Where are the originals kept? =

In a folder with a random name inside your uploads folder. On most servers this folder is also blocked from visitors. The Status tab tells you which protection your server has.

= What happens if I delete Sealmark? =

Its settings are removed. Your images keep their watermarks. Before you switch Sealmark off, it offers to remove the watermarks first. The safe copies of your originals are kept, so you can install Sealmark again later and remove the watermarks. To delete those copies too, tick "Also delete the safe copies of the originals" on the "Images and quality" tab before deleting the plugin.

= I want to crop or rotate a watermarked image in WordPress =

Remove the watermark first, edit the image, then add the watermark again. If you edit an image that already has a watermark, the edited version keeps the old watermark.

= Which image formats are supported? =

JPEG, PNG (transparency kept) and WebP. Animated images are skipped so the animation is not lost. Ownership details are written into JPEG files only.

= My server is missing something =

Sealmark uses the GD image library that most hosts include. The Status tab says what is missing and what to ask your host.

= Can I write the watermark in Arabic or other right-to-left languages? =

Not yet. The included fonts and the GD image library cannot draw joined Arabic letters correctly.

== Screenshots ==

1. Several watermarks (logo, copyright line, "AI-generated" label) with ready-made labels and a live preview.
2. The Watermark column in the Media Library says what happened to each image, with the reason in plain words.
3. Adding watermarks to existing images: progress, counts, and the images that need your attention.
4. The Status tab: "Test it now" runs every step on a test picture, and the server check explains what is missing.
5. Ownership details (creator, copyright, credit) written inside JPEG files.

== Changelog ==

= 1.0.0 =
* First public version.

== Third-party resources ==

Sealmark includes three fonts to draw text watermarks. They are not loaded on your website's pages. Each is released under the SIL Open Font License 1.1, and its licence is in `assets/fonts/`.

* Lato, by Łukasz Dziedzic – https://github.com/google/fonts/tree/main/ofl/lato
* PT Serif, by ParaType – https://github.com/google/fonts/tree/main/ofl/ptserif
* Dancing Script, by The Dancing Script Project Authors – https://github.com/google/fonts/tree/main/ofl/dancingscript
