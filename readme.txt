=== Decamp Importer ===
Contributors: jcarlosrodicio
Tags: import, wix, squarespace, migration, redirects
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import a Wix, Squarespace, GoDaddy, Weebly or Jimdo site exported with Decamp: posts, pages, comments, SEO fields, every image, and 301 redirects.

== Description ==

[Decamp](https://decamp.app) exports a site from Wix, Squarespace, GoDaddy, Weebly or Jimdo as one ZIP: every post and page, their images, videos and documents, and a WordPress export file. This plugin imports that ZIP into WordPress in one go.

What gets imported:

* Posts and pages, with their dates, excerpts, categories and tags.
* Comments, with replies under the comment they answer.
* SEO titles and meta descriptions, for Yoast SEO and Rank Math.
* Every image, video and document, taken from the ZIP into your media library (no hotlinking to your old site), with the featured image and alt text.
* 301 redirects from the old addresses (for example `/post/my-trip` on Wix or `/blog/my-trip` on Squarespace) to the imported posts and pages.

Built for big sites and small hosts:

* The ZIP is uploaded in small pieces, so your host's upload limit doesn't matter. If Decamp split your export into several parts, select them all at once.
* The import runs in short batches with a progress bar, so it doesn't hit your host's time limit. If the tab is closed, it continues where it stopped.
* Importing the same ZIP again skips what is already there: nothing is duplicated.

No export yet? Make one at [decamp.app](https://decamp.app): the inventory of your site and a preview of your posts are free.

= Redirects =

The redirects work once your domain points at this WordPress site, and while this plugin is active. They only answer addresses that would otherwise be a "page not found", so they never get in the way of your own pages.

= External services =

The images, videos and documents are taken from the ZIP. Only when one is missing from the ZIP (exports made with older versions of Decamp, or a file that could not be downloaded during the export) does the plugin download it from its address on your old site, the same address that appears in your exported posts (for example static.wixstatic.com for Wix or images.squarespace-cdn.com for Squarespace). Nothing else is sent or requested: the plugin does not contact decamp.app or any other service.

* Wix: [Terms of Use](https://www.wix.com/about/terms-of-use), [Privacy Policy](https://www.wix.com/about/privacy)
* Squarespace: [Terms of Service](https://www.squarespace.com/terms-of-service), [Privacy Policy](https://www.squarespace.com/privacy)
* GoDaddy: [Terms of Service](https://www.godaddy.com/legal/agreements/universal-terms-of-service-agreement), [Privacy Policy](https://www.godaddy.com/legal/agreements/privacy-policy)
* Weebly (Square): [Terms of Service](https://squareup.com/legal/general/ua), [Privacy Policy](https://squareup.com/legal/general/privacy)
* Jimdo: [Terms of Service](https://www.jimdo.com/info/terms-of-service/), [Privacy Policy](https://www.jimdo.com/info/privacy/)

== Installation ==

1. Install and activate the plugin.
2. Go to Tools → Import → Decamp (or press "Import" under the plugin's name on the Plugins screen).
3. Choose the ZIP from Decamp, without unzipping it (or all its parts), and press "Upload and import".
4. When it finishes, check your posts and pages.

== Frequently Asked Questions ==

= Do I need the WordPress Importer plugin? =

No. This plugin reads the export file itself.

= My export came in several ZIP files =

Select all of them together. Part 1 holds the posts and pages; the other parts hold the rest of the images.

= Can I import again after changing something? =

Yes. Posts and pages already imported (matched by their old address) and images already in your media library are skipped.

= What happens to the uploaded ZIP? =

It is unpacked into a temporary folder under wp-content/uploads/decamp-import with a random name, and the ZIP is deleted right away. The export file is deleted as soon as it has been read: the posts and pages waiting to be imported are kept in the database, not in files. The folder, which then only holds images and files for your media library, is deleted as soon as the import finishes, or when you start over or uninstall the plugin. Your imported content stays.

== Screenshots ==

1. Tools → Import → Decamp: upload the ZIP that Decamp gave you, without unzipping it.
2. The summary when the import finishes: posts, pages, comments and the files added to the media library.
3. The imported posts, with their original dates, categories, tags and comments.

== Changelog ==

= 1.0.0 =
* First release.
