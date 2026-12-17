<template>
    <div class="editor-insert-dialogs">
        <!-- Link -->
        <v-dialog v-model="showLinkDialog" max-width="440">
            <v-card>
                <v-card-title class="text-h6">
                    {{ editingLink ? $t('editor.editLink') : $t('editor.addLink') }}
                </v-card-title>
                <v-card-text>
                    <v-text-field
                        v-model="linkUrl"
                        :label="$t('editor.url')"
                        :placeholder="$t('editor.urlPlaceholder')"
                        :hint="$t('editor.urlHint')"
                        persistent-hint
                        variant="outlined"
                        density="compact"
                        autofocus
                        @keyup.enter="confirmLink"
                    />
                </v-card-text>
                <v-card-actions>
                    <v-btn v-if="editingLink" color="error" variant="text" @click="removeLink">
                        {{ $t('editor.removeLink') }}
                    </v-btn>
                    <v-spacer />
                    <v-btn variant="text" @click="showLinkDialog = false">{{ $t('common.cancel') }}</v-btn>
                    <v-btn color="primary" variant="flat" :disabled="!linkUrl.trim()" @click="confirmLink">
                        {{ $t('common.save') }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <!-- Footnote: written in the small editor, so a note can carry a
             title in italics like any other sentence -->
        <v-dialog v-model="showFootnoteDialog" max-width="560">
            <v-card>
                <v-card-title class="text-h6">
                    {{ footnotePos === null ? $t('editor.addFootnote') : $t('editor.editFootnote') }}
                </v-card-title>
                <v-card-text>
                    <div class="text-caption text-medium-emphasis mb-1">{{ $t('editor.footnoteText') }}</div>
                    <simple-editor
                        v-model="footnoteText"
                        :placeholder="$t('editor.footnotePlaceholder')"
                        :limit="1000"
                        min-height="72px"
                        autofocus
                        @submit="confirmFootnote"
                    />
                    <div class="text-caption text-medium-emphasis mt-2">{{ $t('editor.footnoteHint') }}</div>
                </v-card-text>
                <v-card-actions>
                    <v-btn
                        v-if="footnotePos !== null"
                        color="error"
                        variant="text"
                        @click="removeFootnote"
                    >
                        {{ $t('editor.removeFootnote') }}
                    </v-btn>
                    <v-spacer />
                    <v-btn variant="text" @click="showFootnoteDialog = false">{{ $t('common.cancel') }}</v-btn>
                    <v-btn color="primary" variant="flat" :disabled="!noteHasText" @click="confirmFootnote">
                        {{ $t('common.save') }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <media-picker-modal v-model="showMediaPicker" @select="onMediaSelect" />
    </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import SimpleEditor from './SimpleEditor.vue';
import MediaPickerModal from './MediaPickerModal.vue';
import { noteHtml } from '@/utils/footnotes.js';
import { hasRichText } from '@/utils/richText.js';

/**
 * The three things an editor asks for in a dialog: a link, a note and a
 * picture. They are the same questions wherever the editor stands, so the
 * full editor and the sandbox ask them with this.
 */
const props = defineProps({
    editor: { type: Object, default: null },
});

const showLinkDialog = ref(false);
const showFootnoteDialog = ref(false);
const showMediaPicker = ref(false);
const linkUrl = ref('');
const editingLink = ref(false);
const footnoteText = ref('');
const footnotePos = ref(null);

const noteHasText = computed(() => hasRichText(footnoteText.value));

/**
 * A link typed as `example.com` is a link to a site, not to a page of this
 * one; only something that already says where it goes is left alone.
 */
const normalizeUrl = (value) => {
    const url = (value || '').trim();
    if (!url) return '';
    if (/^(https?:|mailto:|tel:|\/|#)/i.test(url)) return url;
    if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(url)) return `mailto:${url}`;
    return `https://${url}`;
};

const openLink = () => {
    if (!props.editor?.isEditable) return;
    const previousUrl = props.editor.getAttributes('link').href;
    editingLink.value = Boolean(previousUrl);
    linkUrl.value = previousUrl || '';
    showLinkDialog.value = true;
};

const confirmLink = () => {
    const href = normalizeUrl(linkUrl.value);
    if (!href) return;

    props.editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
    showLinkDialog.value = false;
    linkUrl.value = '';
};

const removeLink = () => {
    props.editor.chain().focus().extendMarkRange('link').unsetLink().run();
    showLinkDialog.value = false;
    linkUrl.value = '';
};

const openMedia = () => {
    if (!props.editor?.isEditable) return;
    showMediaPicker.value = true;
};

const onMediaSelect = (imageData) => {
    if (!imageData?.src) return;

    props.editor
        .chain()
        .focus()
        .setImage({ src: imageData.src, alt: imageData.alt || null })
        .run();
};

// The note under the cursor, so one button both adds and changes one
const selectedFootnote = () => {
    const selection = props.editor?.state.selection;
    const node = selection?.node;
    if (node?.type?.name === 'footnote') {
        return { pos: selection.from, text: node.attrs.text || '' };
    }
    return null;
};

const openFootnote = (target = null) => {
    if (!props.editor?.isEditable) return;

    const note = (target && Number.isInteger(target.pos)) ? target : selectedFootnote();
    footnotePos.value = note ? note.pos : null;
    footnoteText.value = note ? note.text : '';
    showFootnoteDialog.value = true;
};

const closeFootnote = () => {
    showFootnoteDialog.value = false;
    footnoteText.value = '';
    footnotePos.value = null;
};

const confirmFootnote = () => {
    const text = noteHtml(footnoteText.value);
    if (!hasRichText(text)) return;

    if (footnotePos.value === null) {
        props.editor.commands.insertFootnote(text);
    } else {
        props.editor.commands.setFootnoteText(footnotePos.value, text);
    }

    closeFootnote();
};

const removeFootnote = () => {
    if (footnotePos.value !== null) props.editor.commands.removeFootnote(footnotePos.value);
    closeFootnote();
};

defineExpose({ openLink, openFootnote, openMedia });
</script>
