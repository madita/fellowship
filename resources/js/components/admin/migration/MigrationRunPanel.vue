<template>
    <v-card :color="panelColor" variant="tonal" class="mb-3">
        <v-card-title class="d-flex flex-wrap align-center ga-3 py-3">
            <!-- Spin only while the run is really writing: a spinner on a dead
                 run is what made a stopped import look alive. -->
            <v-progress-circular
                v-if="live || run.starting"
                indeterminate
                size="22"
                width="2"
            />
            <v-icon v-else :icon="panelIcon" />
            <div class="flex-grow-1" style="min-width: 220px;">
                <div class="text-subtitle-2">{{ panelTitle }}</div>
                <div class="text-body-2 text-medium-emphasis">{{ panelLine }}</div>
                <div v-if="progress.currentItem && live" class="text-caption text-medium-emphasis">
                    {{ $t('migrationDashboard.runningItem', { item: progress.currentItem }) }}
                </div>
            </div>
            <div class="d-flex align-center ga-2">
                <v-btn
                    v-if="active"
                    size="small"
                    :color="stalled ? 'warning' : 'error'"
                    variant="text"
                    :loading="run.cancelling"
                    :disabled="run.cancelling"
                    @click="$emit('cancel')"
                >
                    {{ stalled ? $t('migrationDashboard.markStopped') : $t('common.cancel') }}
                </v-btn>
                <!-- A finished run stays up until it is cleared: its result is
                     the reason the panel was being watched. -->
                <v-btn
                    v-else-if="!run.starting"
                    size="small"
                    variant="text"
                    @click="$emit('dismiss')"
                >
                    {{ $t('migrationDashboard.runDismiss') }}
                </v-btn>
                <v-btn
                    size="small"
                    variant="text"
                    :prepend-icon="run.open ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                    @click="$emit('toggle')"
                >
                    {{ run.open ? $t('common.hide') : $t('common.show') }}
                </v-btn>
            </div>
        </v-card-title>
        <v-progress-linear
            v-if="progress.percentage !== null"
            :model-value="progress.percentage"
            :color="stalled ? 'warning' : 'primary'"
            height="6"
        />
        <v-expand-transition>
            <div v-show="run.open">
                <v-card-text>
                    <v-alert v-if="stalled" type="warning" variant="tonal" density="compact" class="mb-3">
                        {{ $t('migrationDashboard.stalledText', { count: stalledMinutes }) }}
                    </v-alert>
                    <v-row>
                        <v-col cols="12" md="5">
                            <div v-if="run.status" class="text-body-2 mb-1">
                                {{ $t('migrationDashboard.progressStatus', { completed: run.status?.summary?.completed || 0, total: run.status?.summary?.total || 0 }) }}
                                <span v-if="run.status?.summary?.failed" class="text-error">
                                    ({{ $t('migrationDashboard.failedCount', { count: run.status.summary.failed }) }})
                                </span>
                            </div>
                            <v-list density="compact" class="bg-transparent">
                                <v-list-item
                                    v-for="migration in run.status?.migrations || []"
                                    :key="migration.key"
                                    :class="{ 'migration-row--running': migration.status === 'running' && !stalled }"
                                >
                                    <template #prepend>
                                        <v-icon
                                            :icon="rowStatusIcon(migration, stalled)"
                                            :color="rowStatusColor(migration, stalled)"
                                            size="small"
                                        />
                                    </template>
                                    <v-list-item-title class="text-body-2">
                                        {{ migration.name }}
                                        <span v-if="migration.status === 'running' && migration.currentItem" class="text-caption text-medium-emphasis">
                                            - {{ migration.currentItem }}
                                        </span>
                                    </v-list-item-title>
                                    <!-- Why a step failed, next to the step that failed.
                                         The reason used to be readable only in the
                                         output, on another tab. -->
                                    <v-list-item-subtitle v-if="migration.lastError" class="text-error run-error">
                                        {{ migration.lastError }}
                                    </v-list-item-subtitle>
                                    <template #append>
                                        <div class="d-flex align-center ga-2">
                                            <span v-if="migration.total > 0" class="text-caption">
                                                {{ migration.processed }}/{{ migration.total }}
                                            </span>
                                            <v-progress-linear
                                                v-if="migration.status === 'running'"
                                                :model-value="migration.percentage"
                                                :color="stalled ? 'warning' : 'primary'"
                                                style="width: 60px;"
                                                height="6"
                                                rounded
                                            />
                                        </div>
                                    </template>
                                </v-list-item>
                            </v-list>
                            <div v-if="active" class="text-caption text-medium-emphasis">
                                {{ $t('migrationDashboard.runningKeepOpen') }}
                            </div>
                        </v-col>

                        <v-col cols="12" md="7">
                            <div class="d-flex align-center justify-space-between ga-2 mb-1">
                                <span class="text-subtitle-2 d-flex align-center">
                                    <v-icon icon="mdi-console" size="small" class="mr-2" />
                                    {{ $t('migrationDashboard.output') }}
                                </span>
                                <v-select
                                    v-if="run.status?.migrations?.length > 1"
                                    :model-value="run.logFilter"
                                    :items="logOptions"
                                    item-title="name"
                                    item-value="key"
                                    density="compact"
                                    hide-details
                                    style="width: 200px;"
                                    @update:model-value="$emit('filter', $event)"
                                />
                            </div>
                            <div ref="terminal" class="terminal terminal--panel">
                                <empty-state
                                    v-if="run.logs.length === 0"
                                    icon="mdi-console-line"
                                    :title="$t('migrationDashboard.output')"
                                    :text="$t('migrationDashboard.noOutputYet')"
                                    compact
                                    class="terminal-empty"
                                />
                                <div
                                    v-for="(log, index) in run.logs"
                                    :key="index"
                                    class="terminal-line"
                                    :class="'terminal-line--' + log.type"
                                >
                                    <span class="terminal-timestamp">{{ formatTimestamp(log.timestamp) }}</span>
                                    <span class="terminal-type">[{{ log.type.toUpperCase() }}]</span>
                                    <span class="terminal-message">{{ log.message }}</span>
                                </div>
                            </div>
                        </v-col>
                    </v-row>
                </v-card-text>
            </div>
        </v-expand-transition>
    </v-card>
</template>

<script setup>
/**
 * One import, reported in full: its state, its steps and its output.
 *
 * There is one of these per run, stacked newest first, so an import started
 * while an earlier one is still going does not take the earlier one's place.
 * The dashboard owns the run objects and the polling; this only draws one.
 */
import { computed, ref, watch, nextTick } from 'vue';
import { useI18n } from 'vue-i18n';
import EmptyState from '@/components/common/EmptyState.vue';
import {
    isRunActive,
    isRunStalled,
    minutesSinceUpdate,
    runIsLive,
    runSummary,
    statusIcon,
    rowStatusIcon,
    rowStatusColor,
} from '@/utils/migrationRun.js';

const props = defineProps({
    // { batchId, label, status, logs, logFilter, open, starting, cancelling }
    run: { type: Object, required: true },
    // Re-read on every poll so "no progress for N minutes" keeps counting up.
    now: { type: Number, default: () => Date.now() },
});

defineEmits(['cancel', 'dismiss', 'toggle', 'filter']);

const { t } = useI18n();
const terminal = ref(null);

const batch = computed(() => props.run.status);
const progress = computed(() => runSummary(batch.value));
const active = computed(() => isRunActive(batch.value));
const stalled = computed(() => isRunStalled(batch.value, props.now));
const stalledMinutes = computed(() => minutesSinceUpdate(batch.value, props.now));
const live = computed(() => runIsLive(batch.value, props.now));

const panelTitle = computed(() => {
    // A run that was only just asked for has no status yet; its mapping's
    // name is all we can say about it, and it is worth saying.
    if (!batch.value) {
        return props.run.label
            ? t('migrationDashboard.runStartingNamed', { name: props.run.label })
            : t('migrationDashboard.runStarting');
    }
    if (stalled.value) return t('migrationDashboard.stalledTitle');
    if (active.value) return t('migrationDashboard.runningTitle');
    if (batch.value.status === 'completed') return t('migrationDashboard.runDoneTitle');
    if (batch.value.status === 'completed_with_errors') return t('migrationDashboard.runDoneErrorsTitle');
    return t('migrationDashboard.batchProgress');
});

const panelLine = computed(() => {
    if (!batch.value) return t('migrationDashboard.runningQueued');

    const run = progress.value;
    if (!active.value) {
        return t('migrationDashboard.progressStatus', {
            completed: batch.value.summary?.completed || 0,
            total: batch.value.summary?.total || 0,
        });
    }
    if (!run.name || run.status === 'pending') return t('migrationDashboard.runningQueued');

    const rows = run.total > 0
        ? t('migrationDashboard.runningRows', { name: run.name, processed: run.processed, total: run.total })
        : t('migrationDashboard.runningRowsUnknown', { name: run.name, processed: run.processed });

    // A batch of post-import steps runs several migrations in a row.
    return run.steps > 1
        ? rows + ' · ' + t('migrationDashboard.runningSteps', { done: run.stepsDone, total: run.steps })
        : rows;
});

const panelColor = computed(() => {
    if (stalled.value) return 'warning';
    if (active.value || props.run.starting) return 'primary';
    if (batch.value?.status === 'completed_with_errors') return 'error';
    if (batch.value?.status === 'completed') return 'success';
    return undefined;
});

const panelIcon = computed(() => {
    if (stalled.value) return 'mdi-alert-circle-outline';
    return statusIcon(batch.value?.status);
});

const logOptions = computed(() => [
    { key: null, name: t('migrationDashboard.allLogs') },
    ...(batch.value?.migrations || []).map(migration => ({ key: migration.key, name: migration.name })),
]);

const formatTimestamp = (timestamp) => (timestamp ? new Date(timestamp).toLocaleTimeString() : '');

// Follow the output as it arrives, the way a terminal does.
watch(() => props.run.logs.length, () => {
    nextTick(() => {
        if (terminal.value) terminal.value.scrollTop = terminal.value.scrollHeight;
    });
});
</script>

<style scoped>
.migration-row--running {
    background: rgba(var(--v-theme-primary), 0.08);
}

/* Above the tabs the output is a window on the run, not the page: it has to
   leave the mapping list it was started from in view. */
.terminal {
    height: 240px;
    background: rgba(var(--v-theme-on-surface), 0.04);
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 4px;
    color: rgb(var(--v-theme-on-surface));
    font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
    font-size: 12px;
    line-height: 1.4;
    padding: 12px;
    overflow-y: auto;
    overflow-x: hidden;
}

.terminal-empty {
    height: 100%;
}

.terminal-line {
    padding: 1px 0;
    word-break: break-word;
}

.terminal-timestamp {
    color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity));
    margin-right: 8px;
}

.terminal-type {
    margin-right: 8px;
    font-weight: bold;
}

.terminal-line--info .terminal-type { color: rgb(var(--v-theme-info)); }
.terminal-line--log .terminal-type { color: inherit; }
.terminal-line--success .terminal-type { color: rgb(var(--v-theme-success)); }
.terminal-line--warning .terminal-type { color: rgb(var(--v-theme-warning)); }
.terminal-line--error .terminal-type { color: rgb(var(--v-theme-error)); }
.terminal-line--progress .terminal-type { color: rgb(var(--v-theme-secondary)); }

.terminal-message { color: inherit; }
.terminal-line--error .terminal-message { color: rgb(var(--v-theme-error)); }
.terminal-line--warning .terminal-message { color: rgb(var(--v-theme-warning)); }
.terminal-line--success .terminal-message { color: rgb(var(--v-theme-success)); }

/* A list subtitle clamps to one line; an error message needs all of it. */
.run-error {
    -webkit-line-clamp: unset;
    white-space: normal;
}

.mdi-spin {
    animation: spin 1s linear infinite;
}

@keyframes spin {
    from { transform: rotate(0deg); }
    to { transform: rotate(360deg); }
}
</style>
