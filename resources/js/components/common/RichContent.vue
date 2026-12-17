<template>
    <!-- Two roots on purpose: the text keeps whatever classes the page
         styles it with, and the notes stand outside it -->
    <div
        ref="bodyRef"
        class="rich-content"
        v-bind="$attrs"
        v-html="renderedHtml"
        @click="onBodyClick"
    />

    <!-- The notes themselves, numbered the way the markers above are -->
    <section v-if="notes.length" class="footnotes">
        <h2 class="footnotes__title text-overline">{{ $t('editor.footnotes') }}</h2>
        <ol class="footnotes__list">
            <li
                v-for="note in notes"
                :id="note.id"
                :key="note.index"
                class="footnotes__item"
                :class="{ 'footnotes__item--active': activeNote === note.index }"
            >
                <span class="footnotes__text" v-html="note.html" />
                <button
                    type="button"
                    class="footnotes__back"
                    :title="$t('editor.footnoteBack')"
                    @click="goToMarker(note)"
                >
                    ↩
                </button>
            </li>
        </ol>
    </section>
</template>

<script setup>
import { computed, ref } from 'vue';
import { renderRichText } from '@/utils/richText.js';
import { numberFootnotes } from '@/utils/footnotes.js';

/**
 * Text written in one of the editors, drawn for reading.
 *
 * It sanitises, it accepts the plain text that older entries still hold,
 * and it gives footnotes somewhere to land: the markers in the text are
 * numbered in document order and the notes are listed underneath, each
 * reachable from its marker and back again.
 */
defineOptions({ inheritAttrs: false });

const props = defineProps({
    content: { type: String, default: '' },
    // Off for a teaser or a one-line summary, where a note list makes no sense
    footnotes: { type: Boolean, default: true },
});

// Several texts on one page must not share element ids
const uid = `rc-${Math.random().toString(36).slice(2, 9)}-`;

const bodyRef = ref(null);
const activeNote = ref(null);

const rendered = computed(() => {
    const html = renderRichText(props.content);
    if (!props.footnotes) return { html, notes: [] };
    return numberFootnotes(html, uid);
});

const renderedHtml = computed(() => rendered.value.html);
const notes = computed(() => rendered.value.notes);

const flash = (index) => {
    activeNote.value = index;
    window.setTimeout(() => {
        if (activeNote.value === index) activeNote.value = null;
    }, 1600);
};

const scrollTo = (element) => {
    element?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
};

// A marker is not a link: an href would be a route change in this app
const onBodyClick = (event) => {
    const marker = event.target?.closest?.('.footnote-ref');
    if (!marker) return;

    const index = Number.parseInt(marker.getAttribute('data-footnote-index'), 10);
    const note = notes.value.find(entry => entry.index === index);
    if (!note) return;

    event.preventDefault();
    scrollTo(document.getElementById(note.id));
    flash(index);
};

const goToMarker = (note) => {
    scrollTo(bodyRef.value?.querySelector(`[id="${note.refId}"]`));
};

defineExpose({ notes });
</script>

<style scoped>
.rich-content :deep(.footnote-ref) {
    display: inline-block;
    min-width: 1.25em;
    padding: 0 0.2em;
    margin: 0 1px;
    border-radius: 4px;
    background: rgba(var(--v-theme-primary), 0.14);
    color: rgb(var(--v-theme-primary));
    font-size: 0.7em;
    font-weight: 700;
    line-height: 1.5;
    text-align: center;
    vertical-align: super;
    cursor: pointer;
    transition: background 0.15s ease;
}

.rich-content :deep(.footnote-ref:hover) {
    background: rgba(var(--v-theme-primary), 0.3);
}

.footnotes {
    margin-top: 2rem;
    padding-top: 0.75rem;
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.footnotes__title {
    margin-bottom: 0.25rem;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.footnotes__list {
    margin: 0;
    padding-left: 1.5rem;
}

.footnotes__item {
    padding: 2px 4px;
    border-radius: 4px;
    font-size: 0.875rem;
    line-height: 1.6;
    transition: background 0.3s ease;
}

.footnotes__item::marker {
    color: rgb(var(--v-theme-primary));
    font-weight: 600;
}

.footnotes__item--active {
    background: rgba(var(--v-theme-primary), 0.12);
}

.footnotes__text {
    overflow-wrap: anywhere;
}

.footnotes__back {
    margin-left: 0.35rem;
    color: rgb(var(--v-theme-primary));
    cursor: pointer;
}
</style>
