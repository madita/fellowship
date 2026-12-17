<template>
  <div class="writing-session" :class="{ 'writing-session--reached': reached }">
    <!-- The target, read along the top edge rather than as another number -->
    <v-progress-linear
      v-if="target > 0"
      :model-value="progress"
      :color="reached ? 'success' : 'primary'"
      height="3"
      class="writing-session__progress"
    />

    <div class="writing-session__row">
      <div class="writing-session__facts">
        <span class="writing-session__count">{{ $t('editor.wordCount', words) }}</span>

        <span class="writing-session__fact">
          <v-icon size="14" class="mr-1">mdi-pencil-outline</v-icon>
          {{ $t('sandbox.focus.sessionWords', { count: sessionWords }) }}
        </span>

        <span class="writing-session__fact" :class="{ 'writing-session__fact--idle': idle }">
          <v-icon size="14" class="mr-1">{{ idle ? 'mdi-pause-circle-outline' : 'mdi-clock-outline' }}</v-icon>
          {{ elapsed }}
          <span v-if="idle" class="writing-session__idle-label">{{ $t('sandbox.focus.paused') }}</span>
          <v-tooltip activator="parent" location="top">
            {{ idle ? $t('sandbox.focus.pausedHint') : $t('sandbox.focus.elapsedHint') }}
          </v-tooltip>
        </span>

        <span v-if="pace" class="writing-session__fact">
          <v-icon size="14" class="mr-1">mdi-speedometer</v-icon>
          {{ $t('sandbox.focus.pace', { count: pace }) }}
        </span>

        <span v-if="reached" class="writing-session__reached">
          <v-icon size="14" class="mr-1">mdi-check-circle-outline</v-icon>
          {{ $t('sandbox.focus.reached') }}
        </span>
      </div>

      <div class="writing-session__controls">
        <v-btn variant="text" size="small" class="text-none">
          <v-icon start size="16">mdi-target</v-icon>
          {{ target > 0 ? $t('sandbox.focus.targetProgress', { done: sessionWords, target }) : $t('sandbox.focus.setTarget') }}

          <v-menu activator="parent" location="top end" :close-on-content-click="false">
            <v-list density="compact" min-width="200">
              <v-list-subheader>{{ $t('sandbox.focus.target') }}</v-list-subheader>

              <v-list-item
                v-for="preset in presets"
                :key="preset"
                :active="target === preset"
                @click="$emit('update:target', preset)"
              >
                <v-list-item-title>{{ $t('sandbox.focus.targetWords', { count: preset }) }}</v-list-item-title>
              </v-list-item>

              <v-list-item>
                <v-text-field
                  :model-value="target || ''"
                  type="number"
                  min="0"
                  density="compact"
                  variant="outlined"
                  hide-details
                  :label="$t('sandbox.focus.ownNumber')"
                  @update:model-value="value => $emit('update:target', value)"
                />
              </v-list-item>

              <v-list-item v-if="target > 0" @click="$emit('update:target', 0)">
                <v-list-item-title class="text-medium-emphasis">{{ $t('sandbox.focus.noTarget') }}</v-list-item-title>
              </v-list-item>
            </v-list>
          </v-menu>
        </v-btn>

        <v-btn icon variant="text" size="small" @click="$emit('reset')">
          <v-icon size="18">mdi-restart</v-icon>
          <v-tooltip activator="parent" location="top">{{ $t('sandbox.focus.newSession') }}</v-tooltip>
        </v-btn>
      </div>
    </div>
  </div>
</template>

<script setup>
import { TARGET_PRESETS } from '@/composables/useWritingSession.js';

defineProps({
    words: { type: Number, default: 0 },
    sessionWords: { type: Number, default: 0 },
    elapsed: { type: String, default: '0:00' },
    idle: { type: Boolean, default: false },
    target: { type: Number, default: 0 },
    progress: { type: Number, default: 0 },
    reached: { type: Boolean, default: false },
    pace: { type: Number, default: null },
});

defineEmits(['update:target', 'reset']);

const presets = TARGET_PRESETS;
</script>

<style scoped>
.writing-session {
    position: relative;
    background: rgb(var(--v-theme-surface));
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.writing-session__progress {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
}

.writing-session__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 4px 16px;
}

.writing-session__facts {
    display: flex;
    align-items: center;
    gap: 16px;
    flex-wrap: wrap;
    font-size: 0.8125rem;
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
}

.writing-session__count {
    font-weight: 500;
    color: rgb(var(--v-theme-on-surface));
}

.writing-session__fact {
    display: inline-flex;
    align-items: center;
}

.writing-session__fact--idle {
    opacity: 0.7;
}

.writing-session__idle-label {
    margin-left: 6px;
    font-style: italic;
}

.writing-session__reached {
    display: inline-flex;
    align-items: center;
    color: rgb(var(--v-theme-success));
}

.writing-session__controls {
    display: flex;
    align-items: center;
    gap: 2px;
}
</style>
