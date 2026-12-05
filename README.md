# MediaFetch

MediaFetch is a download manager for Nextcloud built around **aria2** and **yt-dlp**.

It continues the NCDownloader / Net loader codebase with support for current Nextcloud releases, per-user download settings, yt-dlp media downloads and a maintainable App Store release process.

## Features

- HTTP/HTTPS downloads through aria2
- BitTorrent and magnet downloads through aria2
- Media downloads through yt-dlp
- yt-dlp playlist handling with per-item import into Nextcloud after post-processing
- Optional yt-dlp chapter splitting, including one audio file per chapter
- Editable download profiles for music, movies, education, language and entertainment, with per-profile folders, quality, formats, naming and splitting
- Duplicate, reorder, rename, hide/delete and restore-default profile actions
- Process an existing Nextcloud media file with ffmpeg when it contains chapter metadata
- Server and in-page completion notifications, plus a Recent downloads sidebar for reusing links
- Live download status for active yt-dlp and aria2 jobs
- Complete and failed download history
- Cancel actions for active yt-dlp and aria2 downloads
- "Stop all downloads & reset" action
- Duplicate destination filenames are skipped instead of creating `(1)`, `(2)`, ... copies
- Per-user download and torrent folders
- Optional per-user aria2 options
- Optional per-user yt-dlp options with a graphical configuration assistant
- Optional torrent search providers: The Pirate Bay, BitSearch, Internet Archive and Academic Torrents
- Administrator-controlled binary paths and aria2 RPC settings
- Support for administrator-managed wrapper scripts, including VPN/network-namespace wrappers
- Existing NCDownloader user/app settings are imported lazily when MediaFetch first reads them

## Requirements

Current App Store compatibility:

- Nextcloud 32–35
- PHP 8.2–8.5
- aria2
- yt-dlp
- ffmpeg for media conversion, extraction and post-processing
- PHP XMLReader for optional Academic Torrents catalog search

> Nextcloud 35 itself requires PHP 8.3 or newer. MediaFetch keeps PHP 8.2 support for installations running supported older Nextcloud releases.

## Installation

### Nextcloud App Store

The recommended way to install MediaFetch is through the Nextcloud App Store:

https://apps.nextcloud.com/apps/mediafetch

After installing the app, install the required external tools on the system or inside the Nextcloud container.

### Debian / Ubuntu

```bash
apt update
apt install aria2 yt-dlp ffmpeg
```

Verify the binaries afterwards:

```bash
aria2c --version
yt-dlp --version
ffmpeg -version
```

MediaFetch is normally executed by the web server / PHP user, so also verify that this user can execute the tools:

```bash
sudo -u www-data aria2c --version
sudo -u www-data yt-dlp --version
sudo -u www-data ffmpeg -version
```

If one of these commands fails, check the configured binary path and file permissions before troubleshooting MediaFetch itself.

## Docker

Installing packages interactively inside a running container is usually temporary. They disappear when the container is recreated.

For a normal Nextcloud Docker installation, use a custom image based on the official Nextcloud image.

### Docker Compose example

Create a `Dockerfile` next to your `compose.yaml`:

```dockerfile
FROM nextcloud:apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        aria2 \
        yt-dlp \
        ffmpeg \
    && rm -rf /var/lib/apt/lists/*
```

Use that Dockerfile in the Nextcloud service:

```yaml
services:
  nextcloud:
    build:
      context: .
      dockerfile: Dockerfile
    restart: unless-stopped

    # Keep the rest of your existing Nextcloud configuration here.
```

Rebuild and restart the container:

```bash
docker compose build --pull
docker compose up -d
```

Verify the tools inside the container:

```bash
docker compose exec nextcloud aria2c --version
docker compose exec nextcloud yt-dlp --version
docker compose exec nextcloud ffmpeg -version
```

And verify them as the Nextcloud web user:

```bash
docker compose exec -u www-data nextcloud aria2c --version
docker compose exec -u www-data nextcloud yt-dlp --version
docker compose exec -u www-data nextcloud ffmpeg -version
```

## Nextcloud AIO

Nextcloud AIO supports adding Alpine packages permanently to the Nextcloud container through `NEXTCLOUD_ADDITIONAL_APKS`.

The AIO default includes `imagemagick`. Because setting `NEXTCLOUD_ADDITIONAL_APKS` overrides the default value, keep `imagemagick` in the list if you still want it installed.

Example for the AIO mastercontainer environment:

```yaml
environment:
  NEXTCLOUD_ADDITIONAL_APKS: "imagemagick aria2 yt-dlp ffmpeg"
```

After recreating/restarting AIO, verify the binaries in the Nextcloud container:

```bash
docker exec nextcloud-aio-nextcloud aria2c --version
docker exec nextcloud-aio-nextcloud yt-dlp --version
docker exec nextcloud-aio-nextcloud ffmpeg -version
```

Also verify execution as `www-data`:

```bash
docker exec -u www-data nextcloud-aio-nextcloud aria2c --version
docker exec -u www-data nextcloud-aio-nextcloud yt-dlp --version
docker exec -u www-data nextcloud-aio-nextcloud ffmpeg -version
```

If the binary is visible as root but not executable as `www-data`, MediaFetch will not be able to use it.

## Releases

On a version bump to `appinfo/info.xml` merged into `master`, GitHub Actions tests and builds MediaFetch, then creates a GitHub release tagged `v<version>` with a compiled tarball and SHA-256 checksum. The version in `package.json` must match the Nextcloud app version.

**The GitHub tarball is not a signed Nextcloud App Store update.** Publishing to the App Store requires packaging and signing with the app developer certificate, followed by an App Store submission.

The release notes for version 2.0.0 are in `docs/releases/2.0.0.md`.

## Configuration

MediaFetch exposes administrator settings and personal settings.

### General Settings

Users can choose their download and torrent folders here.

### Personal Aria2 Settings

These settings are **optional**.

An empty section is valid and means that MediaFetch uses its normal/default aria2 options. Users only need to add entries here when they intentionally want to override supported aria2 options for their own downloads.

### Personal yt-dlp Settings

These settings are **optional** as well.

An empty section is valid. Users only need to add entries when they intentionally want to override supported yt-dlp options.

A graphical assistant offers common video/audio format choices, MP3 conversion, available metadata and thumbnail embedding, subtitles, playlists, speed limits and filename templates. The original advanced options editor is now tucked into an expandable section on the personal settings page, and options already represented by the graphical assistant are not duplicated there. Saving advanced-only parameters preserves the graphical settings. The graphical assistant saves the same personal configuration as the advanced editor; it is not a separate downloader, and these are not per-job profiles.

The settings page uses responsive fields on mobile devices. The main download form defaults to the most recently used profile (falling back to the newest profile) and offers a one-time folder choice the first time a profile is used. Choose **Advanced (personal yt-dlp settings)** to use the saved personal yt-dlp configuration instead of a profile.

### Download profiles

The download form uses a **Download profile** selector. Built-in profiles are **Music**, **Movie**, **Education**, **Language** and **Entertainment**. The **Language** profile has a selectable media type like the other profiles, so one profile covers language video and language audio. Each profile supplies a target folder, media type, quality, format, whole-file and chapter naming, chapter splitting, per-video subfolder, playlist handling, metadata, subtitles and unsplit-original choice. Video profiles can use **Video + audio**: MediaFetch keeps the merged video and also creates a separate audio file. Choose **Same folder** or **Separate folders**; separate mode uses configurable audio/video subfolder names (default `Audio` and `Video`). With chapter splitting enabled, the audio is split into chapter files and the full audio is removed while the video remains a full file. Profiles are editable per user in Personal Settings → Download profiles. The target-folder picker in the download form overrides the profile folder for one download.

Profiles are server-validated. The editor supports renaming, duplicating, reordering, hiding/deleting and restoring all defaults. The older per-download preset ids remain accepted for previously queued or re-downloaded items. The download form remembers the last profile per user in the browser; the first time a profile is selected it offers to set that profile folder and remembers the choice.

### YouTube radio and playlist links

A `watch?v=…&list=RD…&start_radio=1` link is a generated YouTube radio mix, not a single-video link. MediaFetch strips the radio `list`/`start_radio` parameters and downloads only the selected video. Explicit playlist links or non-radio `list` parameters still follow the profile's playlist setting; select a profile with **Single item only** if you want one video.

### Existing files as a source

For an already downloaded MP4/MKV/WebM with embedded chapter metadata, choose **Choose existing media file** in the yt-dlp form. MediaFetch uses ffprobe to detect chapters and ffmpeg to extract audio or split video without re-downloading. If the file has no chapters, the profile's whole-file extraction/copy is used. The source file must be locally available to Nextcloud; remote/external storage that cannot provide a local path is rejected.

### Recent downloads and notifications

The Recent Downloads navigation tab lists recent yt-dlp downloads with a count. Completion, partial salvage and failure events produce a Nextcloud notification with a link to the target folder; the open page also receives its normal toast/banner. Recent rows expose the same folder link and URL clipboard as the other download tables.

### Filename placeholders

Profile naming fields accept yt-dlp output placeholders, including `%(title)s`, `%(id)s`, `%(artist)s`, `%(album)s`, `%(uploader)s`, `%(channel)s`, `%(upload_date)s`, `%(release_year)s`, `%(playlist_index)s`, `%(section_number)03d`, `%(section_title)s`, `%(section_start)s`, `%(section_end)s`, `%(resolution)s`, `%(height)s`, `%(width)s` and `%(ext)s`. The profile editor includes a placeholder reference and optional `parse-metadata`/`replace-in-metadata` rules.

For music downloads, **Filename template (`output`)** and **Artist and title parsing rule (`parse-metadata`)** remain separate settings. A typical `parse-metadata` rule is `%(title)s:(?P<artist>.+?) - (?P<title>.+)`; a filename template such as `%(artist)s - %(title)s.%(ext)s` belongs only in `output`.

### Chapter splitting

Chapter splitting is optional and can be enabled in a profile or by adding `split-chapters` in the personal advanced options. Split files are imported into the chosen Nextcloud folder. The source must provide chapter metadata, for example YouTube chapters or timestamped description chapters.

A profile can place chapters in a per-video subfolder and either keep or remove the unsplit original. Music/audio profiles remove the unsplit intermediate by default when chapter files exist. With an empty subfolder the unsplit original is kept because chapter and original files share the same folder. A source with **no chapter metadata** cannot be split; the profile produces one whole audio/video file. Completed files are imported after yt-dlp/ffmpeg finishes, not one at a time. For frame-accurate cuts, also enable `force-keyframes-at-cuts` in the advanced options; this re-encodes around chapter boundaries and is slower.

### BitTorrent seeding preference

In Personal Settings → BitTorrent seeding, users can select **Stop seeding after the download completes**. For newly created aria2 tasks, this adds the per-download RPC option `seed-time=0`. This option stops post-download seeding; **it does not prevent uploading pieces while a torrent is downloading**. Existing tasks are not changed. When unchecked, the previous aria2 options remain in force.

The two options generated from legacy `ncd_seed_time` / `ncd_seed_ratio` settings now use their valid aria2 names (`seed-time` / `seed-ratio`), only when configured.

Empty arguments that require a value (such as `convert-thumbnails`) are now ignored rather than consuming the next command-line option. Actual no-value flags (such as `embed-metadata`) and `audio-quality=0` are kept as intended. Automated coverage is in `tests/yt-dlp-presets.php`.

### Torrent search providers

The existing search dropdown lists the bundled providers, including The Pirate Bay and BitSearch, alongside **Internet Archive** and **Academic Torrents**. This changes only search discovery; MediaFetch does not enforce a content policy or filter torrent results based on the user's country.

- Internet Archive uses its official Advanced Search API, limited to items with an Archive BitTorrent derivative.
- Academic Torrents uses its officially published `database.xml` feed, cached in Nextcloud's app data for 24 hours to avoid scraping and repeat downloads. The XMLReader PHP extension is required. If the provider is unavailable, other search sources are unaffected.
- Provider availability, search results, torrent health, and content rights are not guaranteed. Search results are third-party data. BitTorrent can upload pieces while downloading; users must determine whether their use complies with applicable laws and licenses.

## Languages

MediaFetch 2.1 uses the Nextcloud account language in its navigation, download/search controls, administrator settings, personal settings and graphical yt-dlp assistant.

- **English** is the source language and fallback.
- **Deutsch** is provided through `l10n/de.json` and `l10n/de.js`.

There is no separate app-level language switch. The language is selected in Nextcloud's personal settings. Technical tool and command-line option names (such as `aria2`, `yt-dlp` or `--embed-metadata`) are intentionally not translated.

Verify the catalogs and interpolation placeholders using `node tests/l10n.cjs`.

The `tests/index-template.php` regression test checks that provider names containing spaces, quotation marks and HTML-special characters remain valid JSON in Nextcloud's data attributes; this prevents the empty main-page failure caused by the new torrent search providers. Nextcloud's own localization tooling may regenerate `l10n/*.js` from the JSON catalogs during installation and updates.

## aria2 RPC

MediaFetch communicates with aria2 through its JSON-RPC interface.

Default values used by MediaFetch are:

- Host: `127.0.0.1`
- Port: `6800`
- RPC token fallback: `ncdownloader123`

Administrators can override the aria2 binary path, RPC host, RPC port and RPC token in the MediaFetch admin settings.

Installing `aria2c` alone does not necessarily mean that the RPC service is currently running.

Useful checks on a normal Linux installation:

```bash
which aria2c
aria2c --version
ss -lntp | grep 6800
ps aux | grep '[a]ria2c'
```

For Nextcloud AIO:

```bash
docker exec nextcloud-aio-nextcloud which aria2c
docker exec nextcloud-aio-nextcloud aria2c --version
docker exec nextcloud-aio-nextcloud sh -c 'ss -lntp 2>/dev/null | grep 6800 || echo "aria2 RPC not listening"'
```

If aria2 is started manually, its RPC host/port/token must match the values configured in MediaFetch.

## External binaries and VPN wrappers

Administrators can configure custom aria2 and yt-dlp binary paths. This makes it possible to point MediaFetch at administrator-managed wrapper scripts, for example when downloads must run in a dedicated VPN network namespace.

Always test the **exact configured path** as the web server user.

Example:

```bash
sudo -u www-data /path/to/aria2-wrapper --version
sudo -u www-data /path/to/yt-dlp-wrapper --version
```

A wrapper script may exist and be executable while the real binary behind it is missing or inaccessible. Testing the complete execution path avoids that ambiguity.

Users do not need direct access to the VPN configuration itself.

## Troubleshooting

### YouTube requires sign-in or cookies

If yt-dlp reports “Sign in to confirm you’re not a bot”, YouTube requires cookies from a signed-in browser session. Export a Netscape-format `cookies.txt`, upload it to Nextcloud Files, then set **Personal Settings → MediaFetch → YouTube cookies file (Nextcloud path)** to that file, for example `/cookies.txt`. The file must be locally readable by Nextcloud. Cookies are per user and are not shared between accounts. MediaFetch passes the resolved local file to yt-dlp as `--cookies`.

### Long downloads and web-server timeouts

MediaFetch runs yt-dlp for the duration of a download. The web server must allow that request to stay open; nginx's default 60-second `fastcgi_read_timeout` can terminate long videos after the transfer has started. Set a suitable timeout for the Nextcloud PHP location, for example:

```nginx
fastcgi_read_timeout 86400s;
```

The download row shows **Processing…** after the transfer reaches 100% while ffmpeg extracts audio, splits chapters or imports files; it updates to complete when that work finishes.

### MediaFetch cannot find aria2 or yt-dlp

Check the binary directly and then as the PHP/web user:

```bash
which aria2c
which yt-dlp

sudo -u www-data aria2c --version
sudo -u www-data yt-dlp --version
```

For Docker or AIO, run the equivalent commands inside the Nextcloud container.

### Personal aria2 / yt-dlp settings are empty

This is normal. They are optional override sections and do not need to contain anything for MediaFetch to work.

### aria2 is installed but downloads do not start

Check whether the JSON-RPC service is listening on the configured host and port:

```bash
ss -lntp | grep 6800
```

Also verify that the configured RPC token matches the token used by the running aria2 process.

## Security

MediaFetch treats downloader options as untrusted user input. Only supported/safe options are intended to be available to unprivileged users.

Options capable of executing arbitrary commands, loading arbitrary local files or replacing the administrator-configured downloader are not intended to be exposed to normal users.

For VPN setups, prefer a narrowly scoped administrator-managed wrapper instead of granting the web server user broad Docker or root privileges.

## Development

Frontend dependencies and build:

```bash
npm install
npm run build
```

PHP dependencies:

```bash
composer install
```

The default development base is the `master` branch. Feature and bug-fix work should be done on separate branches and merged through pull requests.

## License and attribution

MediaFetch is licensed under the **GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)**.

It is based on the original NCDownloader / Net loader project by Jiaxin Huang and subsequent contributors. The existing copyright and license history is retained.

## Links

- Nextcloud App Store: https://apps.nextcloud.com/apps/mediafetch
- GitHub repository: https://github.com/Happyfeet01/mediafetch
- Issue tracker: https://github.com/Happyfeet01/mediafetch/issues


## Support my open-source work

I maintain this project and other open-source tools in my spare time. If my work is useful to you, you can support further development voluntarily:

- [Buy Me a Coffee](https://buymeacoffee.com/sly5ir9ov)
- [Ko-fi](https://ko-fi.com/dermueller)
- [PayPal](https://paypal.me/LarsM1980)

Bug reports, documentation improvements and contributions are just as welcome. Support is entirely optional.
