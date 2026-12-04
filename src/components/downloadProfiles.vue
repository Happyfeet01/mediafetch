<template>
  <div class="section mediafetch-download-profiles">
    <h3>{{ tr('Download profiles') }}</h3>
    <p class="mediafetch-profiles-intro">
      {{ tr('Set the default folder and download options for each profile. Changes apply to future downloads and do not affect files that are already downloaded.') }}
    </p>

    <div v-if="loading" class="mediafetch-profiles-loading">
      {{ tr('Loading profiles…') }}
    </div>
    <div v-else class="mediafetch-profiles-list">
      <details
        v-for="profile in visibleProfiles"
        :key="profile.id"
        class="mediafetch-profile-card"
      >
        <summary class="mediafetch-profile-summary">
          <strong>{{ tr(profile.label) }}</strong>
          <span class="mediafetch-profile-target">{{ profile.target }}</span>
        </summary>

        <div class="mediafetch-profile-body">
          <div class="mediafetch-profile-grid">
            <label class="mediafetch-profile-wide">
              {{ tr('Profile name') }}
              <input v-model.trim="profile.label" type="text" maxlength="60" />
            </label>
            <label class="mediafetch-profile-wide">
              {{ tr('Target folder') }}
              <div class="mediafetch-profile-folder">
                <input v-model.trim="profile.target" type="text" />
                <folderSettings
                  :path="profile.target"
                  :persist="false"
                  @selected="profile.target = $event"
                />
              </div>
            </label>

            <label v-if="!isLanguageProfile(profile)">
              {{ tr('Media type') }}
              <select v-model="profile.media">
                <option value="audio">{{ tr('Audio') }}</option>
                <option value="video">{{ tr('Video') }}</option>
                <option value="both">{{ tr('Video + audio') }}</option>
              </select>
            </label>

            <template v-if="profile.media === 'audio' || profile.media === 'both'">
              <label>
                {{ tr('Audio format') }}
                <select v-model="profile.audio_format">
                  <option value="mp3">MP3</option>
                  <option value="m4a">M4A</option>
                  <option value="opus">Opus</option>
                  <option value="flac">FLAC</option>
                  <option value="best">{{ tr('Best available') }}</option>
                </select>
              </label>
              <label>
                {{ tr('Audio quality') }}
                <select v-model="profile.audio_quality">
                  <option value="">{{ tr('yt-dlp default') }}</option>
                  <option value="0">{{ tr('Highest VBR quality (0)') }}</option>
                  <option value="5">{{ tr('Medium VBR quality (5)') }}</option>
                  <option value="9">{{ tr('Lowest VBR quality (9)') }}</option>
                </select>
              </label>
            </template>

            <template v-if="profile.media === 'video' || profile.media === 'both'">
              <label>
                {{ tr('Video quality') }}
                <select v-model="profile.video_quality">
                  <option value="best">{{ tr('Best available') }}</option>
                  <option value="2160">2160p</option>
                  <option value="1080">1080p</option>
                  <option value="720">720p</option>
                  <option value="480">480p</option>
                </select>
              </label>
              <label>
                {{ tr('Video format') }}
                <select v-model="profile.video_format">
                  <option value="mp4">MP4</option>
                  <option value="mkv">MKV</option>
                  <option value="webm">WebM</option>
                </select>
              </label>
            </template>

            <template v-if="profile.media === 'both'">
              <label>
                {{ tr('Audio and video storage') }}
                <select v-model="profile.media_layout">
                  <option value="together">{{ tr('Same folder') }}</option>
                  <option value="separate">{{ tr('Separate folders') }}</option>
                </select>
              </label>
              <template v-if="profile.media_layout === 'separate'">
                <label>
                  {{ tr('Audio subfolder') }}
                  <input v-model.trim="profile.audio_subfolder" type="text" maxlength="120" placeholder="Audio" />
                </label>
                <label>
                  {{ tr('Video subfolder') }}
                  <input v-model.trim="profile.video_subfolder" type="text" maxlength="120" placeholder="Video" />
                </label>
              </template>
            </template>

            <label class="mediafetch-profile-wide">
              {{ tr('Whole-file naming') }}
              <input v-model.trim="profile.output_template" type="text" placeholder="%(title)s.%(ext)s" />
            </label>

            <label>
              {{ tr('Subfolder per video') }}
              <input v-model.trim="profile.subfolder" type="text" placeholder="%(title).80s" />
            </label>

            <label>
              {{ tr('Playlist') }}
              <select v-model="profile.playlist">
                <option value="auto">{{ tr('Use yt-dlp default') }}</option>
                <option value="yes">{{ tr('Download entire playlist') }}</option>
                <option value="no">{{ tr('Single item only') }}</option>
              </select>
            </label>
          </div>

          <fieldset class="mediafetch-profile-fieldset">
            <legend>{{ tr('Chapters, metadata and subtitles') }}</legend>
            <label class="mediafetch-profile-check">
              <input v-model="profile.split_chapters" type="checkbox" />
              <span>{{ tr('Split chapters') }}</span>
            </label>
            <label class="mediafetch-profile-wide">
              {{ tr('Chapter naming') }}
              <input
                v-model.trim="profile.chapter_template"
                type="text"
                :disabled="!profile.split_chapters"
                placeholder="%(section_number)03d - %(section_title).96s.%(ext)s"
              />
            </label>
            <label class="mediafetch-profile-check">
              <input v-model="profile.embed_metadata" type="checkbox" />
              <span>{{ tr('Embed metadata') }}</span>
            </label>
            <label class="mediafetch-profile-check">
              <input v-model="profile.embed_thumbnail" type="checkbox" />
              <span>{{ tr('Embed thumbnail') }}</span>
            </label>
            <label class="mediafetch-profile-check">
              <input v-model="profile.embed_chapters" type="checkbox" />
              <span>{{ tr('Embed chapters') }}</span>
            </label>
            <label>
              {{ tr('Subtitles') }}
              <select v-model="profile.subtitles">
                <option value="none">{{ tr('Do not download subtitles') }}</option>
                <option value="download">{{ tr('Download subtitles') }}</option>
                <option value="embed">{{ tr('Download and embed subtitles') }}</option>
              </select>
            </label>
            <label>
              {{ tr('Subtitle languages') }}
              <input v-model.trim="profile.subtitle_languages" type="text" placeholder="de,en" />
            </label>
            <label v-if="profile.media !== 'both'" class="mediafetch-profile-check mediafetch-profile-wide">
              <input v-model="profile.keep_original" type="checkbox" />
              <span>{{ tr('Keep unsplit original') }}</span>
            </label>
            <p v-if="profile.media === 'both'" class="mediafetch-profiles-note">
              {{ tr('Video + audio keeps a merged video and an audio file. With Split chapters, the audio is split into chapter files and the full audio is removed; the video remains a full file.') }}
            </p>
            <label class="mediafetch-profile-wide">
              {{ tr('Metadata parser (FROM:TO)') }}
              <input v-model.trim="profile.parse_metadata" type="text" placeholder="%(title)s:(?P<artist>.+?) - (?P<title>.+)" />
            </label>
            <label class="mediafetch-profile-wide">
              {{ tr('Metadata replacement (FIELD:REGEX:REPLACEMENT)') }}
              <input v-model.trim="profile.replace_metadata" type="text" placeholder="title:old:new" />
            </label>
          </fieldset>
          <details class="mediafetch-placeholder-help">
            <summary>{{ tr('Filename placeholders') }}</summary>
            <p>{{ tr('Use yt-dlp fields inside %(...)s, for example title, id, artist, album, uploader, channel, upload_date, release_year, playlist_index, section_number, section_title, section_start, section_end, resolution, height, width and ext.') }}</p>
            <code>%(title)s - %(section_number)03d - %(section_title)s.%(ext)s</code>
          </details>

          <p class="mediafetch-profiles-note">
            {{ tr('Profiles are stored per user. Advanced yt-dlp settings remain available for options not covered here.') }}
          </p>
          <div class="mediafetch-profile-card-actions">
            <button type="button" @click="duplicateProfile(profile)">{{ tr('Duplicate profile') }}</button>
            <button type="button" :disabled="!canMove(profile, -1)" @click="moveProfile(profile, -1)">{{ tr('Move up') }}</button>
            <button type="button" :disabled="!canMove(profile, 1)" @click="moveProfile(profile, 1)">{{ tr('Move down') }}</button>
            <button type="button" class="mediafetch-profile-delete" @click="deleteProfile(profile)">{{ tr('Delete profile') }}</button>
          </div>
        </div>
      </details>
    </div>

    <div v-if="hiddenProfiles.length" class="mediafetch-profiles-hidden">
      <h4>{{ tr('Hidden profiles') }}</h4>
      <div v-for="profile in hiddenProfiles" :key="profile.id" class="mediafetch-hidden-profile">
        <span>{{ tr(profile.label) }}</span>
        <button type="button" @click="restoreProfile(profile)">{{ tr('Restore profile') }}</button>
      </div>
    </div>

    <div class="mediafetch-profile-actions">
      <button type="button" :disabled="saving || loading" @click="addProfile">
        {{ tr('Add profile') }}
      </button>
      <button type="button" :disabled="saving || loading" @click="save">
        {{ saving ? tr('Saving…') : tr('Save profiles') }}
      </button>
      <button type="button" :disabled="saving || loading" @click="restoreDefaults">
        {{ tr('Restore defaults') }}
      </button>
      <button type="button" :disabled="saving || loading" @click="reload">
        {{ tr('Discard changes') }}
      </button>
    </div>
  </div>
</template>

<script>
import helper from '../utils/helper'
import folderSettings from './folderSettings.vue'

export default {
  name: 'downloadProfiles',
  components: {
    folderSettings,
  },
  data() {
    return {
      loading: true,
      saving: false,
      profiles: [],
    }
  },
  computed: {
    sortedProfiles() {
      return [...this.profiles].sort((a, b) =>
        (Number(a.order) || 1000) - (Number(b.order) || 1000)
        || String(a.label).localeCompare(String(b.label))
      )
    },
    visibleProfiles() {
      return this.sortedProfiles.filter((profile) => !profile.hidden)
    },
    hiddenProfiles() {
      return this.sortedProfiles.filter((profile) => profile.hidden)
    },
  },
  methods: {
    tr(message) { return helper.t(message) },
    nextOrder() {
      return this.profiles.reduce((max, profile) => Math.max(max, Number(profile.order) || 0), 0) + 10
    },
    isLanguageProfile(profile) {
      return String(profile.id || '').startsWith('language_')
    },
    normalizeProfiles(data) {
      if (!data || typeof data !== 'object') return []
      return Object.values(data)
        .filter((profile) => profile && typeof profile === 'object')
        .map((profile) => ({ ...profile }))
    },
    addProfile() {
      const base = this.visibleProfiles.find((profile) => profile.id === 'movie') || this.visibleProfiles[0]
      if (!base) return
      const id = 'custom-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 6)
      this.profiles.push({
        ...JSON.parse(JSON.stringify(base)),
        id,
        label: 'New profile',
        target: '/Downloads',
        order: this.nextOrder(),
        hidden: false,
      })
      this.$nextTick(() => {
        const cards = this.$el.querySelectorAll('.mediafetch-profile-card')
        const card = cards[cards.length - 1]
        if (card) card.open = true
      })
    },
    duplicateProfile(profile) {
      const id = 'custom-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 6)
      this.profiles.push({
        ...JSON.parse(JSON.stringify(profile)),
        id,
        label: profile.label + ' copy',
        order: this.nextOrder(),
        hidden: false,
      })
    },
    canMove(profile, direction) {
      const index = this.visibleProfiles.findIndex((item) => item.id === profile.id)
      const target = index + direction
      return index >= 0 && target >= 0 && target < this.visibleProfiles.length
    },
    moveProfile(profile, direction) {
      const ordered = this.visibleProfiles.slice()
      const index = ordered.findIndex((item) => item.id === profile.id)
      const target = index + direction
      if (index < 0 || target < 0 || target >= ordered.length) return
      const other = ordered[target]
      const currentOrder = Number(ordered[index].order) || 0
      const otherOrder = Number(other.order) || 0
      if (currentOrder === otherOrder) {
        ordered.forEach((item, position) => { item.order = (position + 1) * 10 })
      } else {
        ordered[index].order = otherOrder
        other.order = currentOrder
      }
      this.profiles = [...this.profiles]
    },
    deleteProfile(profile) {
      if (String(profile.id).startsWith('custom-')) {
        this.profiles = this.profiles.filter((item) => item.id !== profile.id)
        return
      }
      profile.hidden = true
      helper.info(this.tr('Profile hidden. Restore it below if needed.'))
    },
    restoreProfile(profile) {
      profile.hidden = false
      profile.order = this.nextOrder()
    },
    reload() {
      this.loading = true
      helper.httpClient(helper.generateUrl('/apps/mediafetch/profiles/get'))
        .setMethod('POST')
        .setHandler((data) => {
          this.profiles = this.normalizeProfiles(data)
          this.loading = false
        })
        .setErrorHandler(() => {
          this.loading = false
          helper.error(this.tr('Could not load download profiles.'))
        })
        .send()
    },
    restoreDefaults() {
      if (this.saving) return
      if (!window.confirm(this.tr('Reset all profiles to their defaults? Custom profiles and profile changes will be removed.'))) {
        return
      }
      this.saving = true
      helper.httpClient(helper.generateUrl('/apps/mediafetch/profiles/save'))
        .setData({ profiles: '[]' })
        .setHandler((response) => {
          this.saving = false
          if (!response || response.error) {
            helper.error(response?.error ? this.tr(response.error) : this.tr('Could not save download profiles.'))
            return
          }
          this.profiles = this.normalizeProfiles(response.profiles || {})
          helper.info(this.tr('Profiles restored to defaults.'))
        })
        .setErrorHandler(() => {
          this.saving = false
          helper.error(this.tr('Could not save download profiles.'))
        })
        .send()
    },
    save() {
      if (this.saving) return
      this.saving = true
      helper.httpClient(helper.generateUrl('/apps/mediafetch/profiles/save'))
        .setMethod('POST')
        .setData({ profiles: JSON.stringify(this.profiles) })
        .setHandler((response) => {
          this.saving = false
          if (!response || response.error) {
            helper.error(response?.error ? this.tr(response.error) : this.tr('Could not save download profiles.'))
            return
          }
          if (response.profiles) {
            this.profiles = this.normalizeProfiles(response.profiles)
          }
          helper.info(this.tr('Download profiles saved.'))
        })
        .setErrorHandler(() => {
          this.saving = false
          helper.error(this.tr('Could not save download profiles.'))
        })
        .send()
    },
  },
  mounted() {
    this.reload()
  },
}
</script>

<style scoped lang="scss">
.mediafetch-download-profiles {
  max-width: 880px;

  .mediafetch-profiles-intro,
  .mediafetch-profiles-note {
    color: var(--color-text-maxcontrast);
    line-height: 1.5;
  }

  .mediafetch-profiles-loading {
    padding: 12px 0;
  }

  .mediafetch-profiles-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin: 14px 0;
  }

  .mediafetch-profile-card {
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);
    background: var(--color-main-background);
    overflow: hidden;
  }

  .mediafetch-profile-summary {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 8px 12px;
    padding: 12px 14px;
    cursor: pointer;
    color: var(--color-main-text);

    strong {
      font-size: 15px;
    }
  }

  .mediafetch-profile-target {
    color: var(--color-text-maxcontrast);
    font-size: 13px;
    overflow-wrap: anywhere;
  }

  .mediafetch-profile-body {
    padding: 0 14px 14px;
  }

  .mediafetch-profile-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 12px;
    align-items: end;
  }

  .mediafetch-profile-wide {
    grid-column: 1 / -1;
  }

  label {
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-width: 0;
    color: var(--color-main-text);
  }

  input:not([type="checkbox"]),
  select {
    width: 100%;
    max-width: 100%;
    box-sizing: border-box;
    min-height: 38px;
    padding: 6px;
    color: var(--color-main-text);
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-element);
  }

  input:disabled {
    opacity: 0.6;
    cursor: not-allowed;
  }

  .mediafetch-profile-folder {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;

    input {
      flex: 1 1 220px;
    }
  }

  .mediafetch-profile-fieldset {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 10px 12px;
    margin-top: 14px;
    padding: 12px;
    border: 1px solid var(--color-border);
    border-radius: var(--border-radius-large);

    legend {
      padding: 0 6px;
      color: var(--color-main-text);
      font-weight: 600;
    }
  }

  .mediafetch-profile-check {
    flex-direction: row;
    align-items: center;
    gap: 8px;
    min-height: 32px;

    input {
      flex: 0 0 auto;
      min-width: 18px;
      min-height: 18px;
      margin: 0;
    }

    span {
      overflow-wrap: anywhere;
    }
  }

  .mediafetch-profile-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 12px;

    button {
      padding: 8px 14px;
    }
  }

  .mediafetch-profile-card-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 10px;

    button {
      padding: 6px 10px;
    }
  }

  .mediafetch-profile-delete {
    color: var(--color-error);
  }

  .mediafetch-profiles-hidden {
    margin: 16px 0;
    padding: 12px;
    border: 1px dashed var(--color-border);
    border-radius: var(--border-radius-element, 8px);

    h4 {
      margin: 0 0 8px;
    }
  }

  .mediafetch-hidden-profile {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 4px 0;
  }
}
</style>
