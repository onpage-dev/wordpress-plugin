# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.4.1] - 2026-12-23

### Fixed
- `file_prune` and `/media/unused` no longer delete a file that is used only in an excerpt (a WooCommerce product's short description), in a term's description or in a comment.
- `file_prune` and `/media/unused` no longer delete a file that is used only by its ID in a block's attributes (an ACF block, a gallery or a cover) or in a shortcode (`[gallery ids="…"]` in a text field, WPBakery, Divi, Avada), by a URL next to a full stop, a bracket, a comma or an HTML entity, by a URL-encoded URL, in JSON or in a text inside a serialized value, in WPBakery's Raw HTML, on an ACF option page saved under its own name, as the poster of a video, by the preview image of a PDF or a size in another format, or in a gallery or a player of the files attached to a post (`[gallery]`, `[playlist]`, the gallery block with dynamic content, a `[video]` or `[audio]` with no source).
- A text of up to 1 MB that a visitor writes on the site (a comment, a field of an order) can no longer make `/media/unused`, or a save with `file_prune`, run out of memory or time. A text of several MB still can, when PHP has little memory: the request then fails, and no file in use is deleted.
- `file_prune` and `/media/unused` no longer delete a file when the database fails while they look for its uses: `/media/unused` answers `500 request_failed`, and a save with `file_prune` succeeds and deletes nothing.
- With WPML 4.9, `file_prune` and `/media/unused` no longer keep a replaced image until a later save of its post: the index of media that WPML writes on the post does not count as a use.

### Changed
- The check of where a file is used is faster on sites with many posts and takes less memory: `/media/unused` checks more files in one request.

## [1.4.0] - 2026-12-16

### Added
- `POST /posts`, `POST /woocommerce/products` and `POST /woocommerce/variant-products` accept `file_prune` on each element. With `true`, the files the save replaces (ACF `image`, `file` and `gallery` fields, also inside repeaters, groups and flexible content, the featured image, the product image and gallery) are deleted at the end of the request, when they were imported by On Page® and nothing else uses them; the deleted IDs are listed in the `X-OnPage-Pruned-Media` response header. Default `false`: nothing changes for clients that do not send it.
- `GET /media/unused` lists the attachments imported by On Page® that nothing uses any more, by ascending ID with an `after` cursor, and `DELETE /media/unused` deletes them, either the IDs listed in the body or up to `limit` of them. With WPML Media Translation a file and its per-language copies are kept or deleted together.

## [1.3.0] - 2026-12-10

### Changed
- **Breaking:** `POST /terms` and the WooCommerce endpoints that save terms keep the `slug` and `parent` of an existing term that the request leaves out, where they made the slug from the name again and moved the term to the top level; send `slug: ""` or `parent: null` (`0` on `POST /terms`) for that. With WPML, a translation that such a request creates goes under the translation of the parent that the base term keeps, or to the top level when that parent has no translation in its language; a same-language term with the translated name, under that translation or at the top level, is taken over instead and keeps its parent.

### Fixed
- `POST /terms` and the WooCommerce endpoints that save terms no longer empty the `description` of a term already on the site that they take over by its slug or name when `description` is left out, nor overwrite the languages that a `description`, `slug` or `acf_fields` map leaves out on it, as was already the case for a term found by `local_key`.
- With WPML, `POST /terms` and the WooCommerce endpoints that save terms store the name and the description of a term whose slug a term in another language also has as on any other save. When the request sent that same slug, they used to store them as sent, with `&` instead of `&amp;` and with the HTML that WordPress filters out of a description.

## [1.2.0] - 2026-11-05

### Added
- `POST /posts` accepts `thumbnail`, the featured image of the post: a URL (imported or reused from the Media Library) or an `attachment_id`, or a WPML language map of them. `null`, `""`, `0` or `"0"` removes it, and leaving it out keeps it. A post type without featured image support answers `400 invalid_param`.
- `GET /posts` and `GET /posts/{id}` return `thumbnail_id`, the `attachment_id` of the featured image, or `null`.
- ACF `gallery` fields in `acf_fields` accept a list of remote URLs and/or `attachment_id`s, on every endpoint and as a `repeater`, `group` or `flexible_content` sub-field. Each URL is imported (or reused from the Media Library) like an `image` value, attached to the parent post, and the field stores the attachment IDs in the order sent. A gallery used to be stored as sent, so it took `attachment_id`s only.

### Changed
- An ACF `gallery` item that is neither an existing `attachment_id` nor a valid URL now answers `400 input_invalid`, naming its position (`Field 'photos[2]' in acf_fields must be an existing attachment ID or a valid URL`). It used to be stored as sent.

## [1.1.0] - 2026-10-20

### Added
- `POST /posts` and `POST /woocommerce/products` accept `status: "trash"` to move an existing element to the trash, with every WPML translation and, for products, its variations. Only `local_key` (or `id`, and `type` for posts) is needed; a key that does not exist answers `404 not_found`, and a site with the trash turned off answers `409 trash_disabled`.
- `GET /woocommerce/products` accepts `?status=`, as `GET /posts` does: `trashed` lists the products in the trash, any other value filters by that status. With `local_key`, `?local_key=…&status=trashed` reads a trashed product, which `?local_key=` alone does not return.
- `POST /woocommerce/products` finds a trashed product when its `local_key` is imported again, instead of creating a second product with the same key. With a `status` the product is restored with its ID and variations; without one it is updated and stays in the trash.

### Changed
- **Breaking:** `POST /posts` restores a trashed post only when the payload sends a `status`. Without one the post is updated and stays in the trash. It used to be restored as `draft`.
- `DELETE /woocommerce/products` also deletes the trashed products that hold the `local_key`. A key held only by trashed products used to answer `404 not_found`.
- `POST /woocommerce/products` with an `id` of a trashed product and a `status` restores it properly, variations included. It used to write the status on the product only, leaving its variations in the trash.
- `POST /woocommerce/products` with `status: "trash"` now trashes an existing product and ignores the other fields. It used to save the product with the raw status `trash`, without trashing its variations, and could create a new product already in the trash.

### Fixed
- `GET /posts`, `GET /posts/{id}` and the `POST /posts` and `DELETE /posts` calls that read a post's WPML translations no longer fail with `500 request_failed` ("Call to undefined function wpml_get_content_trid()") on a WPML site that does not load that function in REST requests.

## [1.0.4] - 2026-10-08

### Fixed
- `POST /woocommerce/products` now saves `gallery` on every WPML translation. With WooCommerce Multilingual active, a translation whose gallery was the same as the default language's was left with no gallery of its own, and `GET /woocommerce/products` answered `gallery_image_ids: []` for it.
- `POST /woocommerce/variant-products` no longer rejects a translated variation with `400 invalid_param` ("option '…' is not enabled on the parent product") when its value is offered by its parent. With WPML, the parent's options could be read in another language than the variation's, for example when the update put a variation out of stock.

## [1.0.3] - 2026-10-07

### Added
- WordPress offers new releases as a regular plugin update, under **Plugins** and **Dashboard → Updates**, with one-click and automatic updates. The plugin reads the latest GitHub release (at most once an hour) and offers its `onpage-X.Y.Z.zip`; "View version details" links to the release notes. Updates from 1.0.2 or earlier to 1.0.3 are still done by hand.
- `GET /languages` returns `plugin_version`, so a client can refuse a plugin older than the one it needs.

## [1.0.2] - 2026-10-06

### Fixed
- `POST /woocommerce/products` with a shorter `downloads` list, or `[]`, on a variable product now removes the dropped downloads from the variations that inherited them. They used to keep them.
- A variation that 1.0.1 left skipped as if a site admin had edited its downloads inherits the parent's downloads again at the next sync, without any manual step. 1.0.1 could record downloads in its fingerprint that the variation no longer had. A variation an admin edits from now on is still left alone.

## [1.0.1] - 2026-09-30

### Added
- `DELETE /terms` now deletes by `local_key`, like `DELETE /posts`: send `{"local_key": …, "taxonomy": …}` or use `?keyfield=local_key`, and every WPML translation holding the key is deleted. An ID, plain or as `{"id": …}`, still deletes that term only. Without a taxonomy, a key held in several taxonomies answers `409 ambiguous_local_key`.

### Changed
- The `409 duplicate_title` and `409 duplicate_local_key` messages of `POST /posts` now always carry `Element N`, like the other per-element errors.
- With Advanced Custom Fields older than 6.1, every endpoint now answers `500 acf_version_unsupported`, naming the active version, and the admin shows a notice. Such calls used to fail with a generic `500 request_failed`.

### Fixed
- `POST /terms`, the WooCommerce term endpoints (brands, categories, tags, attribute terms) and `POST /woocommerce/variant-products` no longer overwrite a language that a language map leaves out on update: `{"description": {"en": "Comfy"}}` now changes only the English description instead of copying it into the other translations.
- `POST /terms` and the WooCommerce term endpoints no longer clear the description of an existing term when the payload omits `description`.
- `POST /woocommerce/variant-products` now writes shared values, such as `props.regular_price`, to every existing translated variation, including those in a language that no map in the payload contains.
- `POST /posts` and `POST /woocommerce/products` no longer overwrite a language that a language map leaves out on update: `{"title": {"en": "Red Chair"}}` now renames only the English translation instead of every language in the WPML group.
- `POST /woocommerce/products` no longer publishes an existing product when the payload has no `status`: an update keeps the current status of every language. A new product still defaults to `publish`.
- `POST /woocommerce/products` with `attributes: null` or `{}` now removes every attribute of the product, global `pa_*` attributes included, instead of the custom ones only. A non-empty `attributes` object still keeps the global attributes it does not name.
- A plugin-managed variation built on an attribute that `POST /woocommerce/products` removes from its product, for example with `"pa_color": null`, is now made `private`. It used to stay published and purchasable, because WooCommerce no longer reported the removed attribute on the variation.
- `POST /posts` no longer empties the title and writes `"Array"` as the content of every language when an update sends a language map with no active language, for example `{"title": {"es": "Silla"}}` on an it/en site. Such a map now leaves every language as it is, as it already did for `acf_fields`, `files` and products.
- `POST /posts` now answers `400 invalid_param` (`Parameter 'title' is required`) when a new post's `title` map has no non-empty title in an active language, for example `{"fr": "Chaise"}` on a site without `fr`. It used to create a post with an empty title, or fail with `500 request_failed`.
- `DELETE /posts` and `DELETE /terms` now answer `400 input_invalid` for a boolean `local_key`, as a plain element with `?keyfield=local_key` or as `{"local_key": true}`. `true` used to delete the object with `local_key` `"1"`.
- `null` on the enum and boolean `props` of `POST /woocommerce/products` and `POST /woocommerce/variant-products` (`stock_status`, `backorders`, `catalog_visibility`, `tax_status`, `manage_stock`, `featured`, `reviews_allowed`, …) now leaves the value as it is, instead of resetting it to a default or to `false`.

## [1.0.0] - 2026-09-28

### Added
- REST API under `/wp-json/onpage/v1` that receives structured data from On Page® from any client. Requests authenticate with a token generated on the plugin's settings page.
- Creation and update of post types, ACF field groups, taxonomies, terms, posts and media, as idempotent upserts keyed by `local_key`.
- WooCommerce integration: products, variations, global attributes and their terms, categories, tags and brands.
- WPML integration for multilingual sites. Per-language values are sent as `{"<lang>": …}` maps.
- Media import from URL, deduplicated by On Page® storage segment.
- `POST /migration` to upgrade the data already on a site after a change of internal format.
- Requirements: WordPress 7.1, PHP 8.2 and an active Advanced Custom Fields. Without ACF the plugin registers no routes and shows a notice in the admin.

[1.4.1]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.4.1
[1.4.0]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.4.0
[1.3.0]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.3.0
[1.2.0]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.2.0
[1.1.0]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.1.0
[1.0.4]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.0.4
[1.0.3]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.0.3
[1.0.2]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.0.2
[1.0.1]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.0.1
[1.0.0]: https://github.com/onpage-dev/wordpress-plugin/releases/tag/v1.0.0
