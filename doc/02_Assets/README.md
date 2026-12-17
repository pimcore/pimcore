---
title: Assets
description: Managing binary files in Pimcore - images, videos, documents, and other media.
---

# Assets

Assets are files managed within the Pimcore system, organized in a hierarchical folder structure.
Together with [Documents and Data Objects](https://github.com/pimcore/platform-version/blob/2026.x/doc/01_Pimcore_Overview/03_Pimcore_Data_Elements.md),
they form the three fundamental element types in Pimcore.
Common asset types include images, videos, PDFs, and Office documents.
Because all three element types exist within the same system, updating an image in one place
updates it everywhere it is used, whether on a website, in a product record, or in an export feed.

![Pimcore Assets](../img/pimcore_assets.png)

## Supported File Types

Pimcore can store any file type as an asset. For many formats, it generates preview images
directly in Pimcore Studio:

- **Images** - all common formats such as JPG, PNG, EPS, PSD, TIFF, SVG, and more
  (see [ImageMagick formats](https://imagemagick.org/script/formats.php) for the full list)
- **Videos** - AVI, MP4, MKV, MOV, and others
  (see [FFmpeg formats](https://www.ffmpeg.org/general.html#File-Formats) for the full list)
- **Documents** - Microsoft Office formats (DOCX, PPTX, XLSX), PDF, RTF, and others
  (see [LibreOffice documentation](https://wiki.documentfoundation.org/images/1/13/1_-_File_Formats.odt) for the full list)

## Metadata

Assets support two kinds of metadata:

- **Embedded metadata** (EXIF, IPTC, XMP) - Pimcore reads and displays embedded metadata
  from uploaded files as read-only information. It cannot edit embedded metadata.
- **Custom metadata** - editable, localizable metadata fields that you define and manage
  within Pimcore. These can be accessed via the PHP API and used across all output channels.

See [Working with Assets via PHP API](./04_Working_with_Assets_via_PHP_API.md) for metadata
access examples and predefined system metadata fields.

### Running the Workers

The asset processing runs in the
[Symfony Messenger queue](https://github.com/pimcore/platform-version/blob/2026.x/doc/03_Getting_Started/01_Installation/03_Advanced_Installation_Topics/01_Symfony_Messenger.md)
and needs these core transports, which a single worker can consume together:

| Transport | Used for |
|---|---|
| `pimcore_core` | Video conversion, cleanup of thumbnails, folder preview images, pre-generated thumbnails, page previews, version cleanup, sanity checks |
| `pimcore_asset_update` | Update tasks of images, videos and documents (meta data, dimensions, page count, preview thumbnail) |
| `pimcore_maintenance`, `pimcore_scheduled_tasks` | The maintenance tasks and the scheduled tasks |
| `pimcore_image_optimize` | Optimization of generated thumbnails with the format `SOURCE` or an auto format, while `image_optimizers` is enabled (the default) |

```bash
bin/console messenger:consume pimcore_core pimcore_asset_update pimcore_maintenance pimcore_scheduled_tasks pimcore_image_optimize \
    --memory-limit=250M --time-limit=3600
```

A worker handles one message of the first listed transport that has messages and then starts over, so the
order of the transports is their priority. Keep `pimcore_image_optimize` last: a message is queued for every
distinct thumbnail file that is generated, and the public thumbnail URLs can request many of them, so a backlog
there must not hold up the update tasks of new assets. For the same reason the transports are separate; give
`pimcore_image_optimize` a worker of its own (`bin/console messenger:consume pimcore_image_optimize`) when you
need to scale it independently.

### Backfilling Metadata

Embedded metadata is extracted asynchronously, together with image dimensions, video duration
and document page count, when an asset is added or its file is changed. The extraction runs as an
update task in the
[Symfony Messenger queue](https://github.com/pimcore/platform-version/blob/2026.x/doc/03_Getting_Started/01_Installation/03_Advanced_Installation_Topics/01_Symfony_Messenger.md),
under the `pimcore_asset_update` queue. Assets that were uploaded while that queue was not
consumed therefore have no embedded metadata - the *Embedded Meta Info* tab stays empty.

Such assets can be added back to the queue with:

```bash
bin/console pimcore:assets:add-to-update-task-queue --missing-metadata
```

Only assets that are actually missing the metadata are queued, so the command can be run on an
existing installation without re-processing every asset. It can be narrowed down further with
`--id`, `--parent` and `--path-pattern`, and combined with `--retry-failed` to include assets whose
processing failed before.

An asset keeps counting as missing its metadata until its update task has run, so running the
command again before the queue has drained adds such assets a second time. That is safe - the
extraction is simply repeated - but it is wasted work, so leave enough time between runs when
scheduling the command.

## Thumbnails and Format Conversion

Pimcore provides a thumbnail processing engine that generates optimized output variants
from source assets: resized images, transcoded videos, and document previews.
Upload a single high-resolution image, and the system generates all required variants
(dimensions, formats, quality levels) on the fly.

See [Working with Thumbnails](./01_Working_with_Thumbnails/README.md) for configuration
and usage details.

## Access Control

All assets are publicly accessible via their URL by default.
For confidential files, Pimcore provides options to restrict access through web server
rules or application-level permission checks.

See [Restricting Public Asset Access](./02_Restricting_Public_Asset_Access.md) for details.

## Integration

- [Accessing Assets via WebDAV](./03_Accessing_Assets_via_WebDAV.md) - connect to the
  asset tree using the WebDAV protocol
- [Working with Assets via PHP API](./04_Working_with_Assets_via_PHP_API.md) - CRUD
  operations, listings, custom settings, and metadata management
