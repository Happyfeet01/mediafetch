<template>
  <form class="main-form" id="nc-vue-unified-form" :action="path">
    <input type="hidden" id="target" :value="dlPath" />
    <input v-if="downloadType === 'ytdl'" type="hidden" id="source" :value="sourcePath" />
    <div class="downloader-ip">
      <button type="button" :disabled="ipLoading" @click="checkIp">
        {{ ipLoading ? tr('Checking IP…') : tr('Check downloader IP') }}
      </button>
      <span role="status">{{ ipStatus }}</span>
    </div>
    <div class="options-group">
      <div
        class="magnet-link http-link option-buttons active-button"
        @click.prevent="whichType('aria2', $event)"
      >
        HTTP/MAGNET
      </div>
      <div
        class="ytdl-link option-buttons"
        @click.prevent="whichType('ytdl', $event)"
      >
        yt-dlp
      </div>
      <div
        class="search-torrents option-buttons"
        @click.prevent="whichType('search', $event)"
      >
        {{ searchLabel }}
      </div>
    </div>
    <div class="action-group">
      <div class="download-input-container" v-if="inputType === 'download'">
        <textInput :placeholder="placeholder" :dataType="downloadType"></textInput>
        <div class="download-folder-row">
          <folderSettings :path="dlPath" :persist="false" @selected="dlPath = $event"></folderSettings>
        </div>
        <div v-if="downloadType === 'ytdl'" class="download-source-row">
          <fileSettings :path="sourcePath" @selected="sourcePath = $event"></fileSettings>
          <span v-if="sourcePath" class="download-source-path">{{ sourcePath }}</span>
          <button v-if="sourcePath" type="button" class="download-source-clear" @click="sourcePath = ''">
            {{ tr('Clear') }}
          </button>
        </div>
        <div v-if="downloadType === 'ytdl'" class="download-preset-row">
          <label for="select-value-profile">{{ tr('Download profile') }}</label>
          <select id="select-value-profile" v-model="selectedProfile" @change="profileChanged">
            <option v-for="profile in profileList" :key="profile.id" :value="profile.id">
              {{ tr(profile.label) }}
            </option>
            <option value="personal">{{ tr('Advanced (personal yt-dlp settings)') }}</option>
          </select>
          <div class="download-profile-actions">
            <button type="button" class="download-profile-config" @click="configureProfiles">
              {{ tr('Configure profiles') }}
            </button>
          </div>
          <p>{{ tr('The profile controls split chapters, naming, quality, format and default folder. You can still choose a folder for this download.') }}</p>
          <div v-if="firstUseProfile" class="download-profile-first-use">
            <p>{{ tr('First time using this profile. Choose where its downloads should go.') }}</p>
            <div class="download-profile-first-use-actions">
              <folderSettings
                :path="firstUseProfile.target || dlPath"
                :persist="false"
                @selected="setProfileFolder"
              />
              <button type="button" class="download-profile-keep" @click="keepDefaultFolder">
                {{ tr('Keep default folder') }}
              </button>
            </div>
          </div>
        </div>
        <div class="download-controls-container">
          <uploadFile
            v-if="downloadType === 'aria2'"
            @uploadfile="uploadFile"
            :path="uris.upload_url"
          ></uploadFile>
          <actionButton className="download-button" @clicked="download">
            {{ tr('Start download') }}
          </actionButton>
        </div>
      </div>
      <searchInput
        v-else
        @search="search"
        @optionSelected="optionCallback"
        :selectOptions="searchOptions"
      ></searchInput>
    </div>
    <p v-if="downloadType === 'search'" class="mediafetch-torrent-notice" role="note">
      {{ torrentNotice }}
    </p>
  </form>
</template>
<script>
import textInput from "./textInput";
import searchInput from "./searchInput.vue";
import actionButton from "./actionButton";
import uploadFile from "./uploadFile";
import { translate as t } from "@nextcloud/l10n";
import folderSettings from "./folderSettings.vue";
import fileSettings from "./fileSettings.vue";

import helper from "../utils/helper";

const APP_ID = "mediafetch";

export default {
  inject: ["settings", "search_sites"],
  data() {
    return {
      ipLoading: false,
      ipStatus: t(APP_ID, 'Not checked yet'),
      checkedValue: false,
      path: this.uris.aria2_url,
      dlPath: this.settings.settings.ncd_downloader_dir,
      sourcePath: "",
      inputType: "download",
      downloadType: "aria2",
      placeholder: t(APP_ID, "Paste your http/magnet link here"),
      searchLabel: t(APP_ID, "Search Torrents"),
      searchOptions: Array.isArray(this.search_sites)
        ? this.search_sites.map((site) => ({ ...site, label: site.name === 'sliderkz' ? t(APP_ID, 'Music (slider.kz)') : site.label }))
        : this.noOptions(),
      selectedProfile: "personal",
      usedProfiles: {},
      firstUseProfile: null,
      profileList: Object.values(this.settings?.settings?.profiles || {}).filter((profile) => !profile.hidden),
      torrentNotice: t(APP_ID, 'Search results are supplied by external providers and are not verified by MediaFetch. BitTorrent downloads may also upload data to others. Users are responsible for complying with applicable laws and licenses.'),
    };
  },
  components: {
    textInput,
    actionButton,
    searchInput,
    uploadFile,
    folderSettings,
    fileSettings,
  },
  methods: {
    tr(message) { return t(APP_ID, message); },
    configureProfiles() {
      window.location.href = this.settings.settings.personal_url;
    },
    storageKey(suffix) {
      const uid = this.settings?.settings?.uid || 'anonymous';
      return `mediafetch:${suffix}:${uid}`;
    },
    readStored(key, fallback) {
      try {
        const raw = window.localStorage.getItem(this.storageKey(key));
        return raw === null ? fallback : JSON.parse(raw);
      } catch (_) {
        return fallback;
      }
    },
    writeStored(key, value) {
      try {
        window.localStorage.setItem(this.storageKey(key), JSON.stringify(value));
      } catch (_) { /* private mode or quota: keep the in-memory state */ }
    },
    isProfileUsed(id) {
      return Boolean(this.usedProfiles[id]);
    },
    markProfileUsed(id) {
      if (!id || id === 'personal' || this.usedProfiles[id]) {
        return;
      }
      this.usedProfiles = { ...this.usedProfiles, [id]: true };
      this.writeStored('used-profiles', this.usedProfiles);
    },
    restoreProfile() {
      const valid = (id) => id === 'personal' || this.profileList.some((profile) => profile.id === id);
      let preferred = this.readStored('last-profile', null);
      if (!valid(preferred)) {
        preferred = this.profileList.length ? this.profileList[this.profileList.length - 1].id : 'personal';
      }
      this.selectedProfile = preferred;
      this.profileChanged();
    },
    rememberProfile() {
      this.writeStored('last-profile', this.selectedProfile);
    },
    profileChanged() {
      this.rememberProfile();
      this.firstUseProfile = null;
      if (this.selectedProfile === "personal") {
        this.dlPath = this.settings.settings.ncd_downloader_dir || "/Downloads";
        return;
      }
      const profile = this.profileList.find((item) => item.id === this.selectedProfile);
      if (profile && profile.target) {
        this.dlPath = profile.target;
      }
      if (profile && !this.isProfileUsed(profile.id)) {
        this.firstUseProfile = profile;
      }
    },
    setProfileFolder(path) {
      const id = this.selectedProfile;
      if (!id || id === 'personal') {
        return;
      }
      helper.httpClient(helper.generateUrl('/apps/mediafetch/profiles/target'))
        .setData({ id, target: path })
        .setHandler((data) => {
          if (!data || data.error) {
            helper.error(t(APP_ID, data?.error || 'Could not save the profile folder.'));
            return;
          }
          const profiles = data.profiles || {};
          this.profileList = Object.values(profiles).filter((profile) => !profile.hidden);
          this.settings.settings.profiles = profiles;
          this.dlPath = path;
          this.markProfileUsed(id);
          this.firstUseProfile = null;
          helper.info(t(APP_ID, 'Profile folder updated to {path}', { path }));
        })
        .setErrorHandler(() => {
          helper.error(t(APP_ID, 'Could not save the profile folder.'));
        })
        .send();
    },
    keepDefaultFolder() {
      if (this.firstUseProfile) {
        this.markProfileUsed(this.firstUseProfile.id);
      }
      this.firstUseProfile = null;
    },
    checkIp() {
      this.ipLoading = true;
      this.ipStatus = t(APP_ID, 'Checking…');
      helper.httpClient(helper.generateUrl('/apps/mediafetch/aria2/external-ip'))
        .setMethod('GET')
        .setHandler((data) => {
          this.ipLoading = false;
          this.ipStatus = data.ip
            ? t(APP_ID, 'External downloader IP: {ip} (as of {time})', { ip: data.ip, time: new Date(data.checkedAt).toLocaleTimeString() })
            : t(APP_ID, 'Unknown IP – check failed');
        })
        .setErrorHandler((xhr) => {
          this.ipLoading = false;
          let detail = xhr?.status ? `HTTP ${xhr.status}` : t(APP_ID, 'Network error');
          try {
            const response = JSON.parse(xhr.responseText);
            if (response.error) detail = response.error;
          } catch (_) { /* Non-JSON responses still show the HTTP status. */ }
          this.ipStatus = t(APP_ID, 'Unknown IP – {detail}', { detail });
        }).send();
    },
    whichType(type, event) {
      const element = event.target;
      const nodeList = document.querySelectorAll(".option-buttons");
      nodeList.forEach((node) => {
        node.classList.remove("active-button");
      });
      element.classList.toggle("active-button");
      this.downloadType = type;
      if (type === "aria2") {
        this.placeholder = t(APP_ID, "Paste your http/magnet link here");
        this.path = this.uris.aria2_url;
      } else if (type === "ytdl") {
        this.placeholder = t(APP_ID, "Paste your media link here");
        this.path = this.uris.ytd_url;
      } else {
        this.path = this.uris.search_url;
      }
      this.inputType = type === "search" ? "search" : "download";
    },
    download(event) {
      if (this.firstUseProfile) {
        this.markProfileUsed(this.firstUseProfile.id);
      }
      this.firstUseProfile = null;
      this.$emit("download", event);
    },
    search(event, vm) {
      this.$emit("search", event, vm);
    },
    uploadFile(event, vm) {
      this.$emit("uploadfile", event, vm);
    },
    optionCallback(option) {
      if (option.key === "sliderkz") {
        this.searchLabel = t(APP_ID, "Search Music");
      } else {
        this.searchLabel = t(APP_ID, "Search Torrents");
      }
    },
    noOptions() {
      return [{ name: "nooptions", label: t(APP_ID, "No Options") }];
    },
  },
  mounted() {
    this.usedProfiles = this.readStored('used-profiles', {});
    this.restoreProfile();
  },
  name: "mainForm",
  props: {
    uris: Object,
    uri: String,
  },
};
</script>
<style lang="scss">
@use "../css/variables.scss" as *;

#nc-vue-unified-form {
  display: flex;
  width: 100%;
  min-height: $column-height;
  height: auto;
  flex-wrap: wrap;
  .downloader-ip {
    flex-basis: 100%;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 8px;
    padding: 8px;
    font-size: 13px;
    background-color: var(--color-main-background, #fff);
    color: var(--color-main-text, #222);
    border: 1px solid var(--color-border, #ccc);
    border-radius: var(--border-radius-element, 8px);

    > span {
      color: inherit;
      overflow-wrap: anywhere;
    }

    > button {
      height: auto;
      color: inherit;
      background-color: var(--color-background-dark, #ededed);
      border: 1px solid var(--color-border, #ccc);
      border-radius: var(--border-radius-element, 8px);
    }
  }
  font-size: medium;
  .download-profile-actions {
    margin: 8px 0 0;
  }
  .download-profile-config {
    padding: 6px 12px;
    border: 1px solid var(--color-border, #ccc);
    border-radius: var(--border-radius-element, 8px);
    background: var(--color-main-background, #fff);
    color: var(--color-main-text, #222);
    cursor: pointer;
  }
  .download-profile-first-use {
    margin-top: 8px;
    padding: 10px 12px;
    border: 1px solid var(--color-border, #ccc);
    border-radius: var(--border-radius-element, 8px);
    background: var(--color-background-dark, #ededed);

    p {
      margin: 0 0 8px;
      color: var(--color-main-text, #222);
    }
  }
  .download-profile-first-use-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }
  .download-profile-keep {
    padding: 6px 12px;
    border: 1px solid var(--color-border, #ccc);
    border-radius: var(--border-radius-element, 8px);
    background: var(--color-main-background, #fff);
    color: var(--color-main-text, #222);
    cursor: pointer;
  }
  .download-source-row {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 8px;
    flex: 1 1 100%;
  }
  .download-source-path {
    overflow-wrap: anywhere;
    font-family: monospace;
    font-size: 12px;
  }
  .mediafetch-torrent-notice {
    flex: 1 1 100%;
    max-width: 100%;
    margin: 8px 0 0;
    padding: 10px 12px;
    line-height: 1.45;
    font-size: 13px;
    border-left: 3px solid var(--color-border);
    border-radius: var(--border-radius-element);
    color: var(--color-main-text);
    background: var(--color-background-dark);
  }
  .action-group {
    width: 100%;
  }
  .options-group,
  .action-group > div {
    display: flex;
    width: auto;
    height: 100%;
    position: relative;
  }
  .options-group {
    flex-wrap: wrap;
    gap: 4px;
  }
  .options-group > .option-buttons {
    margin: 0;
    padding: 8px 14px;
    outline: 0;
    font-weight: bold;
    font-size: 13px;
    font-family: inherit;
    vertical-align: baseline;
    cursor: pointer;
    white-space: nowrap;
    min-height: 34px;
    width: auto;
    background-color: var(--color-background-dark, #ededed);
    color: var(--color-main-text, #222);
    border: 1px solid var(--color-border, #ccc);
    border-radius: var(--border-radius-pill, 20px);
    transition: background-color 0.2s, color 0.2s, border-color 0.2s;
    &:hover,
    &:focus {
      background-color: var(--color-primary-element-light, #b8d4e8);
      color: var(--color-primary-element-text, #fff);
      border-color: var(--color-primary-element, #0082c9);
    }
  }
  .options-group > .option-buttons.active-button {
    background-color: var(--color-primary-element, #0082c9);
    color: var(--color-primary-element-text, #fff);
    border-color: var(--color-primary-element, #0082c9);
  }

  .action-group {
    flex: 2;
    & > div {
      border: 1px solid var(--color-border, #565687);
      & > div,
      & > select {
        height: 100%;
        display: flex;
        padding: 0px;
        margin: 0px;
      }
      & > div[class$="-controls-container"] {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
        & div,
        & select {
          height: 100%;
          color: var(--color-main-text, #181616);
          font-size: medium;
          background-color: var(--color-background-dark, #bdbdcf);
        }
      }
    }
  }

  .checkboxes {
    border-radius: 0%;
  }
  .download-button.btn-primary,
  .search-button.btn-primary {
    color: var(--color-primary-element-text, #fff);
    background-color: var(--color-primary-element, #2d3f59);
    border-color: var(--color-primary-element, #1e324f);
    border-radius: 0%;
  }
  .download-button.btn-primary:hover,
  .search-button.btn-primary:hover {
    background-color: var(--color-primary-element-hover, #191a16);
  }

  .magnet-link,
  .choose-file,
  .ytdl-link,
  .search-torrents {
    color: var(--color-main-text, #181616);
  }

  .checkboxes {
    background-color: var(--color-background-dark, #c4c4d9);
    padding: 5px 1px;
  }
  input,
  select,
  button {
    margin: 0px;
    border: 0px;
    padding: 10px;
    height: 100%;
  }
  button {
    white-space: nowrap;
  }
}
@media only screen and (min-width: 1025px) {
  #nc-vue-unified-form {
    flex-direction: column;
    gap: 12px;

    .downloader-ip {
      flex-basis: auto;
      margin-bottom: 0;
      justify-content: center;
    }

    .options-group {
      height: auto;
      justify-content: center;
    }

    .action-group {
      flex: 0 0 auto;
      min-width: 0;
    }
  }
}
@media only screen and (max-width: 1024px) {
  #nc-vue-unified-form {
    display: flex;
    flex-flow: column;
    row-gap: 10px;
    height: auto;

    .options-group {
      display: flex;
      flex-wrap: wrap;
      width: 100%;
      height: auto;
      gap: 6px;
    }

    .options-group > .option-buttons {
      flex: 1 1 auto;
      min-width: calc(33% - 6px);
      text-align: center;
    }

    .action-group > div {
      display: flex;
      width: 100%;
      height: $column-height;
      border: 0px;
      flex-flow: column nowrap;
      & > div {
        margin: 5px 1px;
      }
      & > div[class$="-controls-container"] {
        display: flex;
        justify-content: flex-start;
      }
    }
  }
}
@media only screen and (max-width: 600px) {
  #nc-vue-unified-form {
    height: auto;
    row-gap: 8px;
    padding: 8px;

    .options-group {
      flex-direction: column;
      width: 100%;
      height: auto;
    }
    .options-group > .option-buttons {
      width: 100%;
      min-width: unset;
      text-align: center;
      min-height: 44px;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .action-group > div {
      flex-direction: column;
      width: 100%;
      height: auto;
    }
  }
}

/* Download form: intuitive vertical reading order on desktop and mobile. */
#nc-vue-unified-form {
  .action-group > .download-input-container {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
    height: auto;
    min-height: 0;
    border: 0;
    width: 100%;
    min-width: 0;

    > .text-input-link,
    > .download-folder-row,
    > .download-preset-row,
    > .download-controls-container {
      box-sizing: border-box;
      display: flex;
      flex: 0 0 auto;
      height: auto;
      min-height: 0;
      width: 100%;
      min-width: 0;
      padding: 0;
      margin: 0;
      border: 0;
    }

    > .download-folder-row {
      justify-content: stretch;

      .downloader-folder-settings {
        width: 100%;
        min-height: 44px;
        height: auto !important;
      }
    }

    > .download-preset-row {
      flex-direction: column;
      align-items: stretch;
      gap: 6px;
      padding: 10px;
      border: 1px solid var(--color-border, #ccc);
      border-radius: var(--border-radius-element, 8px);
      background-color: var(--color-main-background);
      color: var(--color-main-text);

      label {
        font-weight: 600;
      }

      select {
        box-sizing: border-box;
        display: block;
        height: auto;
        width: 100%;
        min-height: 44px;
        max-width: 100%;
        padding: 8px 10px;
        color: var(--color-main-text);
        background: var(--color-main-background);
        border: 1px solid var(--color-border);
        border-radius: var(--border-radius-element, 8px);
      }

      p {
        margin: 0;
        font-size: 12px;
        line-height: 1.5;
        color: var(--color-text-maxcontrast);
      }
    }

    > .download-controls-container {
      align-items: stretch;
      justify-content: flex-end;
      gap: 10px;
      flex-wrap: wrap;

      .download-button {
        min-height: 46px;
        flex: 1 1 auto;
        border-radius: var(--border-radius-element, 8px);
        font-weight: 600;
      }
    }
  }
}
@media only screen and (max-width: 600px) {
  #nc-vue-unified-form .action-group > .download-input-container {
    height: auto !important;
    > .download-controls-container {
      display: flex;
      flex-direction: column;
      height: auto;

      .download-button {
        width: 100%;
        min-height: 48px;
      }
    }
  }
}
</style>
