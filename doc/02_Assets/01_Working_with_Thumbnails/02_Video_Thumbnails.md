---
title: Video Thumbnails
description: Transcoding videos and extracting preview images using FFMPEG.
---

# Video Thumbnails

Pimcore can convert any video to web formats automatically. It can also capture
a custom preview image from the video.

> **IMPORTANT**
> To use all the following functionalities, you must install FFMPEG on the server.
> It is pre-installed in the official [Pimcore Docker images](https://hub.docker.com/r/pimcore/pimcore); for details, see
> [System Requirements](https://github.com/pimcore/platform-version/blob/2026.x/doc/03_Getting_Started/01_Installation/01_System_Requirements.md#additional-server-software).

## Explanation of the Transformations

> The transformations are adapters for the [FFMPEG Filters and Options](https://ffmpeg.org/documentation.html)
> and most of the configuration is equivalent.

| Transformation | Description | FFMPEG-Filter |
|----------------|-------------|---------------|
| ORIGINAL VIDEO | This is the video which is used in the following transformations | NONE ;-) |
| COLOR CHANNEL MIXER | Adjust video input frames by re-mixing color channels | [`-fv colorchannelmixer`](https://ffmpeg.org/ffmpeg-filters.html#colorchannelmixer) |
| SET FRAMERATE | Convert the video to specified constant frame rate by duplicating or dropping frames as necessary| [`-fv fps`](https://ffmpeg.org/ffmpeg-filters.html#fps-1) |
| CUT | Set video starting and ending position | [`-ss` and `-t`](https://ffmpeg.org/ffmpeg.html#Main-options) |
| MUTE | Remove the audio stream | [`-an`](https://ffmpeg.org/ffmpeg.html#Audio-Options) |


## Using Video Thumbnails in Your Code

### Examples - Image Snapshots

```php
$asset = Asset::getById(123);
if($asset instanceof Asset\Video) {

   // get a preview image thumbnail of the video, resized to the configuration of "myThumbnail"
   echo $asset->getImageThumbnail("myThumbnail");

   // get a snapshot (image) out of the video at the time of 10 secs. (see second parameter)
   // using a dynamic image thumbnail configuration
   echo $asset->getImageThumbnail(["width" => 250], 10);
}
```

### Examples - Video Transcoding

`getThumbnail()` returns an array with a `status` key (`finished`, `inprogress`, or failure)
and, when finished, a `formats` key containing paths to the transcoded files.

```php
$asset = Asset::getById(123);
if($asset instanceof Asset\Video) {

   $thumbnail = $asset->getThumbnail("myVideoThumbnail"); // returns an array
   if($thumbnail["status"] == "finished") {
      p_r($thumbnail["formats"]); // transcoding finished, print the paths to the different formats
      /*
         OUTPUTS:
         Array(
             "mp4" => "/Sample%20Content/Videos/123/video-thumb__123__myVideoThumbnail...mp4",
             "webm" => "/Sample%20Content/Videos/123/video-thumb__123__myVideoThumbnail...webm"
         )
      */
   } else if ($thumbnail["status"] == "inprogress")  {
      echo "transcoding in progress, please wait ...";
   } else {
      echo "transcoding failed :(";
   }
}
```

#### Frontend paths outside of a frontend request

`getThumbnail()` returns frontend paths (prefixed with `pimcore.assets.frontend_prefixes.thumbnail` and
URL-encoded) only while a frontend request is being handled. In any other context, e.g. a CLI command, a cron job or
a Messenger worker, the paths are returned as stored. Use `getFrontendThumbnail()` to get the frontend paths
regardless of the context:

```php
$thumbnail = $asset->getFrontendThumbnail("myVideoThumbnail");
```

It takes the same arguments as `getThumbnail()` and returns the same structure. The
`pimcore.frontend.path.asset.video.thumbnail` event is dispatched in either case.

### Adaptive Bitrate Video-Streaming

This feature generates a MPEG-DASH (.mpd) file for adaptive bitrate video-streaming.

When you define transformations based on bitrates in the thumbnail config, the `.mpd` file
is generated with bitrate streams. The `.mpd` file is referenced in the generated `<video>` tag.

You need to include a polyfill for all major browsers to support adaptive bitrate video-streaming:
https://github.com/Dash-Industry-Forum/dash.js

```twig
{{ pimcore_video('campaignVideo', {
        width: auto,
        height: auto,
        thumbnail: 'new'
    }) }}
```

generates:

```html
<video width="100%" height="auto" controls="controls" class="pimcore_video" preload="auto" src="blob:http://xyz/01f91372-ddd8-4d3f-ac85-e420432d9704">
    <source type="video/mp4" src="/videodata/955/video-thumb__955__campaignVideo/Volkswagen-Van.mp4">
    <source type="application/dash+xml" src="/videodata/955/video-thumb__955__campaignVideo/Volkswagen-Van.mpd">
</video>
```

## Running the Transcoding Workers

Videos are transcoded asynchronously by Symfony Messenger workers. The messages use their own transport,
`pimcore_video_convert`, so that a long transcoding never delays other messages (cleanup, version deletion,
preview images, ...) and so that it can run on dedicated machines, for example with a better CPU or GPU.
Without a worker that consumes it, the thumbnails of new videos stay in the status `inprogress`:

```bash
bin/console messenger:consume pimcore_video_convert --time-limit=3600
```

A worker transcodes one video at a time. There is no global lock: start as many workers as you want to
transcode videos in parallel, and keep in mind that FFmpeg is CPU intensive. To process the videos in the
`pimcore_core` queue again, route the message to it in your project configuration:

```yaml
framework:
    messenger:
        routing:
            'Pimcore\Messenger\VideoConvertMessage': pimcore_core
```

## Using with the Video Editable

See [Video Editable](../../01_Documents/02_Templates/03_Editables/38_Video.md).
