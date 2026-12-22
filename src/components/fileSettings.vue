<template>
  <button
    type="button"
    class="mediafetch-file-settings"
    :title="title"
    :data-path="path"
    @click="handler"
  >
    {{ buttonLabel }}
  </button>
</template>
<script>
import { FilePickerClosed, getFilePickerBuilder } from "@nextcloud/dialogs";
import "@nextcloud/dialogs/style.css";
import { translate as t } from "@nextcloud/l10n";

const APP_ID = "mediafetch";

export default {
  name: "fileSettings",
  props: {
    path: String,
  },
  computed: {
    title() {
      return t(APP_ID, "Choose existing media file");
    },
    buttonLabel() {
      return t(APP_ID, "Choose existing media file");
    },
  },
  methods: {
    handler(event) {
      event.preventDefault();
      const picker = getFilePickerBuilder(t(APP_ID, "Choose an existing media file"))
        .allowDirectories(false)
        .setMimeTypeFilter([
          "video/mp4",
          "video/x-matroska",
          "video/webm",
          "video/quicktime",
          "audio/mpeg",
          "audio/mp4",
          "audio/ogg",
          "audio/flac",
        ])
        .setMultiSelect(false)
        .startAt(this.path || "/")
        .setButtonFactory((selection) => [
          {
            label: t(APP_ID, "Use this file"),
            variant: "primary",
            callback: (nodes) => {
              const node = Array.isArray(nodes) ? nodes[0] : (Array.isArray(selection) ? selection[0] : null);
              const selectedPath = node && node.path ? node.path : "";
              if (selectedPath) {
                this.$emit("selected", selectedPath);
              }
            },
          },
        ])
        .build();

      picker.pick().catch((error) => {
        if (!(error instanceof FilePickerClosed)) {
          console.error(error);
        }
      });
    },
  },
};
</script>
<style scoped lang="scss">
.mediafetch-file-settings {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 42px;
  padding: 0 12px;
  border: 1px solid var(--color-border, #ccc);
  border-radius: var(--border-radius-element, 8px);
  background: var(--color-main-background, #fff);
  color: var(--color-main-text, #222);
  cursor: pointer;
}
</style>
