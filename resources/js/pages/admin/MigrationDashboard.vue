<template>
    <div>
        <page-header
            :title="$t('migrationDashboard.title')"
            :subtitle="$t('migrationDashboard.description')"
            icon="mdi-database-arrow-right-outline"
            :breadcrumbs="[$crumb('admin'), $crumb('settings'), $t('migrationDashboard.title')]"
            :back-to="{ name: 'admin-settings-category', params: { category: 'integrations' } }"
            fluid
        >
            <template #actions>
                <template v-if="tab === 'runs'">
                    <v-btn
                        color="primary"
                        variant="elevated"
                        prepend-icon="mdi-play"
                        :disabled="anyRunLive || selectedMigrations.length === 0"
                        :loading="starting"
                        @click="startMigrations"
                    >
                        {{ $t('migrationDashboard.runSelected', { count: selectedMigrations.length }) }}
                    </v-btn>
                    <v-btn
                        color="warning"
                        variant="tonal"
                        prepend-icon="mdi-play-circle"
                        :disabled="anyRunLive"
                        :loading="starting"
                        @click="runAll"
                    >
                        {{ $t('migrationDashboard.runAll') }}
                    </v-btn>
                </template>
            </template>

            <!-- Tab order follows the real migration order. The tab *values*
                 stay as they are — other screens deep-link to them. -->
            <v-tabs v-model="tab" color="primary">
                <v-tab value="sources">
                    <v-icon start>mdi-database-outline</v-icon>
                    <span class="font-weight-bold me-1">1.</span>{{ $t('migrationTool.tabSources') }}
                </v-tab>
                <v-tab value="mappings">
                    <v-icon start>mdi-swap-horizontal</v-icon>
                    <span class="font-weight-bold me-1">2.</span>{{ $t('migrationTool.tabMappings') }}
                </v-tab>
                <v-tab value="runs">
                    <v-icon start>mdi-auto-fix</v-icon>
                    <span class="font-weight-bold me-1">3.</span>{{ $t('migrationTool.tabRuns') }}
                    <v-badge
                        v-if="anyRunActive"
                        dot
                        inline
                        :color="anyRunLive ? 'primary' : 'warning'"
                    />
                </v-tab>
                <v-tab value="legacyUsers">
                    <v-icon start>mdi-account-convert</v-icon>
                    <span class="font-weight-bold me-1">4.</span>{{ $t('migrationTool.tabLegacyUsers') }}
                </v-tab>
                <v-tab value="links">
                    <v-icon start>mdi-link-variant</v-icon>
                    <span class="font-weight-bold me-1">5.</span>{{ $t('migrationTool.tabLinks') }}
                </v-tab>
            </v-tabs>
        </page-header>

        <v-container fluid>
        <!-- One box per import, newest first, each with its own progress and
             its own output. Imports are started one after another, so a
             single box meant the one you start now wiped the one before it
             off the screen. A box goes up the moment its button is pressed,
             before the request that starts the import has answered. -->
        <div ref="runStackRef">
            <!-- Why a run can look frozen: with the sync queue driver the
                 import happens inside the request that asked for it, and a
                 big table can outlive that request. -->
            <v-alert
                v-if="queueSync && runs.length"
                type="info"
                variant="tonal"
                density="compact"
                class="mb-3"
            >
                {{ $t('migrationDashboard.queueSyncHint') }}
            </v-alert>
            <migration-run-panel
                v-for="run in runs"
                :key="run.key"
                :run="run"
                :now="runNow"
                @cancel="cancelRun(run)"
                @dismiss="dismissRun(run)"
                @toggle="run.open = !run.open"
                @filter="setLogFilter(run, $event)"
            />
        </div>

        <!-- The order of the whole migration, with live state per step. -->
        <v-card class="mb-4">
            <v-card-title class="d-flex align-center justify-space-between text-subtitle-1 font-weight-medium">
                <span class="d-flex align-center">
                    <v-icon icon="mdi-map-marker-path" class="me-2" />
                    {{ $t('migrationDashboard.guideTitle') }}
                </span>
                <v-btn
                    variant="text"
                    size="small"
                    :prepend-icon="guideOpen ? 'mdi-chevron-up' : 'mdi-chevron-down'"
                    @click="toggleGuide"
                >
                    {{ guideOpen ? $t('migrationDashboard.guideHide') : $t('migrationDashboard.guideShow') }}
                </v-btn>
            </v-card-title>
            <v-expand-transition>
                <div v-show="guideOpen">
                    <v-card-text class="pt-0">
                        <div class="text-body-2 text-medium-emphasis mb-4">{{ $t('migrationDashboard.guideIntro') }}</div>
                        <div class="d-flex flex-wrap ga-4">
                            <div
                                v-for="step in guideSteps"
                                :key="step.key"
                                class="guide-step"
                                :class="{
                                    'guide-step--done': step.done,
                                    'guide-step--current': step.current && !step.done,
                                }"
                            >
                                <div class="d-flex align-center ga-2 mb-1">
                                    <v-avatar
                                        size="28"
                                        :color="step.done ? 'success' : (step.current ? 'primary' : undefined)"
                                        :variant="step.done || step.current ? 'flat' : 'tonal'"
                                    >
                                        <v-icon v-if="step.done" icon="mdi-check" size="small" />
                                        <span v-else class="text-caption font-weight-bold">{{ step.number }}</span>
                                    </v-avatar>
                                    <span class="text-subtitle-2">{{ $t('migrationDashboard.' + stepTitleKeys[step.key]) }}</span>
                                </div>
                                <div class="text-caption text-medium-emphasis mb-2 guide-step__state">{{ stepState(step) }}</div>
                                <v-btn
                                    size="small"
                                    :variant="step.current && !step.done ? 'tonal' : 'text'"
                                    :color="step.current && !step.done ? 'primary' : undefined"
                                    append-icon="mdi-arrow-right"
                                    @click="tab = step.tab"
                                >
                                    {{ $t('migrationDashboard.guideOpen') }}
                                </v-btn>
                            </div>
                        </div>
                    </v-card-text>
                </div>
            </v-expand-transition>
        </v-card>

        <v-skeleton-loader v-if="!tab" type="card" />
        <v-window v-else v-model="tab">
        <v-window-item value="sources">
            <migration-sources
                @notify="onNotify"
                @changed="fetchOverview"
                @tested="sourceTested = true"
            />
        </v-window-item>

        <v-window-item value="mappings">
            <migration-mappings
                @notify="onNotify"
                @run-starting="onImportStarting"
                @run="onImportRun"
                @run-failed="onImportFailed"
                @changed="fetchOverview"
            />
        </v-window-item>

        <v-window-item value="legacyUsers">
            <migration-legacy-users :initial-search="legacyUsersSearch" @notify="onNotify" @changed="fetchOverview" />
        </v-window-item>

        <v-window-item value="links">
            <migration-links @notify="onNotify" />
        </v-window-item>

        <v-window-item value="runs">
        <v-row>
            <!-- Post-import steps -->
            <v-col cols="12" md="5">
                <v-card>
                    <v-card-title class="text-subtitle-1 font-weight-medium">{{ $t('migrationDashboard.postStepsTitle') }}</v-card-title>
                    <v-card-text>
                        <div class="text-body-2 text-medium-emphasis mb-3">{{ $t('migrationDashboard.postStepsIntro') }}</div>
                        <v-alert
                            v-if="!anyImportRun"
                            type="warning"
                            density="compact"
                            class="mb-3"
                        >
                            {{ $t('migrationDashboard.postStepsNoImports') }}
                        </v-alert>

                        <div v-for="group in groups" :key="group.key" class="mb-4">
                            <div v-if="groups.length > 1" class="d-flex align-center mb-2">
                                <v-checkbox
                                    :model-value="isGroupSelected(group.key)"
                                    :indeterminate="isGroupPartiallySelected(group.key)"
                                    :disabled="anyRunLive"
                                    hide-details
                                    density="compact"
                                    @update:model-value="toggleGroup(group.key, $event)"
                                />
                                <span class="text-subtitle-1 font-weight-medium">{{ group.name }}</span>
                            </div>

                            <v-list density="compact">
                                <v-list-item
                                    v-for="(migration, index) in getMigrationsForGroup(group.key)"
                                    :key="migration.key"
                                >
                                    <template #prepend>
                                        <v-checkbox
                                            v-model="selectedMigrations"
                                            :value="migration.key"
                                            :disabled="anyRunLive"
                                            hide-details
                                            density="compact"
                                        />
                                    </template>
                                    <v-list-item-title>
                                        <span class="text-medium-emphasis me-1">{{ migration.order || index + 1 }}.</span>
                                        {{ migration.name }}
                                    </v-list-item-title>
                                    <v-list-item-subtitle>{{ migration.description }}</v-list-item-subtitle>
                                    <template #append>
                                        <migration-status-chip
                                            v-if="getMigrationStatus(migration.key)"
                                            :status="getMigrationStatus(migration.key)"
                                        />
                                    </template>
                                </v-list-item>
                            </v-list>
                        </div>
                    </v-card-text>
                </v-card>

                <!-- Archive imported forum -->
                <v-card class="mt-4">
                    <v-card-title class="text-subtitle-1 font-weight-medium">{{ $t('migrationTool.forumArchive') }}</v-card-title>
                    <v-card-text>
                        <div class="text-caption text-medium-emphasis mb-3">{{ $t('migrationTool.forumArchiveHint') }}</div>
                        <v-text-field
                            v-model="archiveCategory"
                            :label="$t('migrationTool.forumArchiveCategory')"
                            placeholder="Archiv"
                            density="compact"
                        />
                        <v-checkbox
                            v-model="archiveLockThreads"
                            :label="$t('migrationTool.forumArchiveLock')"
                            density="compact"
                            hide-details
                            class="mb-2"
                        />
                        <v-btn
                            color="primary"
                            variant="tonal"
                            :loading="archiving"
                            :disabled="!archiveCategory || archiving"
                            @click="archiveForum"
                        >
                            {{ $t('migrationTool.forumArchiveRun') }}
                        </v-btn>
                    </v-card-text>
                </v-card>
            </v-col>

            <!-- What ran before. Clicking a batch loads it into the panel
                 above, where a running one reports too. -->
            <v-col cols="12" md="7">
                <v-card v-if="history.length > 0">
                    <v-card-title class="text-subtitle-1 font-weight-medium">{{ $t('migrationDashboard.recentBatches') }}</v-card-title>
                    <v-card-text class="pa-0">
                        <v-list density="compact">
                            <v-list-item
                                v-for="batch in history"
                                :key="batch.batchId"
                                :disabled="loadingBatchId !== null"
                                @click="loadBatch(batch.batchId)"
                            >
                                <template #prepend>
                                    <v-progress-circular
                                        v-if="loadingBatchId === batch.batchId"
                                        indeterminate
                                        size="20"
                                        width="2"
                                    />
                                    <v-icon
                                        v-else
                                        :icon="statusIcon(batch.status)"
                                        :color="statusColor(batch.status)"
                                    />
                                </template>
                                <v-list-item-title class="text-body-2 text-truncate">
                                    {{ batchTitle(batch) }}
                                </v-list-item-title>
                                <v-list-item-subtitle>
                                    {{ formatDate(batch.startedAt) }}
                                </v-list-item-subtitle>
                                <template #append>
                                    <v-chip
                                        :color="statusColor(batch.status)"
                                        variant="tonal"
                                        size="x-small"
                                    >
                                        {{ batch.completed }}/{{ batch.totalMigrations }}
                                    </v-chip>
                                </template>
                            </v-list-item>
                        </v-list>
                    </v-card-text>
                </v-card>
            </v-col>
        </v-row>
        </v-window-item>
        </v-window>

        <!-- Snackbar -->
        <v-snackbar v-model="snackbar.show" :color="snackbar.color" :timeout="3000">
            {{ snackbar.text }}
        </v-snackbar>
        </v-container>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onUnmounted, nextTick } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import axios from 'axios';
import MigrationSources from '@/components/admin/migration/MigrationSources.vue';
import MigrationMappings from '@/components/admin/migration/MigrationMappings.vue';
import MigrationLegacyUsers from '@/components/admin/migration/MigrationLegacyUsers.vue';
import MigrationLinks from '@/components/admin/migration/MigrationLinks.vue';
import MigrationRunPanel from '@/components/admin/migration/MigrationRunPanel.vue';
import PageHeader from '../../components/common/PageHeader.vue';
import { useDialog } from '@/composables/useDialog.js';
import { buildGuideSteps, postStepsDone, sortByOrder } from '@/utils/migrationGuide.js';
import {
    isRunActive,
    isRunStalled,
    minutesSinceUpdate,
    runIsLive,
    statusColor,
    statusIcon,
} from '@/utils/migrationRun.js';

const { t } = useI18n();
const dialog = useDialog();

// Components
const MigrationStatusChip = {
    props: ['status'],
    template: `
        <v-chip :color="color" variant="tonal" size="small">{{ label }}</v-chip>
    `,
    computed: {
        color() {
            const colors = {
                running: 'primary',
                completed: 'success',
                failed: 'error',
            };
            return colors[this.status];
        },
        label() {
            return this.status?.charAt(0).toUpperCase() + this.status?.slice(1) || '';
        },
    },
};

// State — deep-linkable: /admin/migrations?tab=legacyUsers&search=Name
const route = useRoute();
const deepLinkedTab = ['runs', 'sources', 'mappings', 'legacyUsers'].includes(route.query.tab)
    ? route.query.tab
    : null;
// Without a deep link the tab is decided once the overview is in: sources
// first when there is nothing to import from yet, mappings otherwise.
const tab = ref(deepLinkedTab);
const legacyUsersSearch = ref(typeof route.query.search === 'string' ? route.query.search : '');
const migrations = ref([]);
const groups = ref([]);
const selectedMigrations = ref([]);
const starting = ref(false);
const loadingBatchId = ref(null);
const history = ref([]);
const pollingInterval = ref(null);
const OVERVIEW_REFRESH_EVERY = 5;
let pollTick = 0;

// One entry per import, newest first, each with its own status, output and
// box. Imports are started one after another, so a single slot meant the one
// you started now wiped the one before it off the screen.
//
//   { key, batchId, label, status, logs, logFilter, open, starting, cancelling }
//
// batchId is null until we know it: an import is reported the moment its
// button is pressed, which is before the request that starts it has answered.
const runs = ref([]);
// Finished boxes are kept, but not without end.
const MAX_RUNS = 6;
let runKey = 0;
// Re-read on every poll so "no progress for N minutes" keeps counting up.
const runNow = ref(Date.now());
const runStackRef = ref(null);

// Guide state — counts only, fetched alongside the tabs so the guide is
// right even for tabs that were never opened.
const sources = ref([]);
const mappings = ref([]);
const legacyUsers = ref([]);
const sourceTested = ref(false);
const importsRunFlag = ref(null);
// Counted by the overview request, so the guide can say how the link
// report stands without loading the report itself
const linkReport = ref({ scanned: false, broken: 0 });
const ranPostKeys = ref([]);
// With the sync queue driver an import runs inside the request that asked
// for it. Worth saying, because that is what makes a long one look hung.
const queueSync = ref(false);

const GUIDE_STORAGE_KEY = 'migrationGuideOpen';
const guideOpen = ref(true);

const stepTitleKeys = {
    source: 'stepSourceTitle',
    mappings: 'stepMappingsTitle',
    imports: 'stepImportsTitle',
    post: 'stepPostTitle',
    legacy: 'stepLegacyTitle',
    links: 'stepLinksTitle',
};

const snackbar = reactive({
    show: false,
    text: '',
    color: 'success',
});

// Computed
// A run still to finish: one we are waiting on a batch id for, or one the
// API still calls pending or running.
const runIsPending = (run) => run.starting || isRunActive(run.status);
const anyRunActive = computed(() => runs.value.some(runIsPending));

// Only a run that is actually writing may hold the post-import controls shut.
// A dead import would otherwise block the next step with no way out.
const anyRunLive = computed(() => runs.value.some(run => runIsLive(run.status, runNow.value)));

// A box for an import, newest first. Finished boxes make way once there are
// too many of them; a run still going is never dropped.
const addRun = ({ batchId = null, label = '', starting = false }) => {
    const run = reactive({
        key: ++runKey,
        batchId,
        label,
        status: null,
        logs: [],
        logFilter: null,
        open: true,
        starting,
        cancelling: false,
    });
    runs.value = [run, ...runs.value];

    if (runs.value.length > MAX_RUNS) {
        const keep = [];
        for (const entry of runs.value) {
            if (keep.length < MAX_RUNS || runIsPending(entry)) keep.push(entry);
        }
        runs.value = keep;
    }

    // The run button sits in a long list of mappings, so the stack at the top
    // of the page can be well above the fold when it has something to say.
    nextTick(() => {
        runStackRef.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    return run;
};

const findRun = (batchId) => runs.value.find(run => run.batchId === batchId);

// A finished box is cleared by hand, not by a timer: its result is the reason
// it was being watched.
const dismissRun = (run) => {
    runs.value = runs.value.filter(entry => entry !== run);
    if (!anyRunActive.value) stopPolling();
};

const setLogFilter = (run, key) => {
    run.logFilter = key ?? null;
    fetchRunLogs(run);
};

const importedMappingCount = computed(() =>
    mappings.value.filter(mapping => mapping.last_run?.status === 'completed').length
);

// The backend tells us whether anything was imported; fall back to what
// the mappings report.
const anyImportRun = computed(() =>
    importsRunFlag.value === null ? importedMappingCount.value > 0 : !!importsRunFlag.value
);

const guideSteps = computed(() => buildGuideSteps({
    sourceCount: sources.value.length,
    sourceTested: sourceTested.value,
    mappingCount: mappings.value.length,
    importedMappingCount: importedMappingCount.value,
    importsRun: anyImportRun.value,
    postStepCount: migrations.value.length,
    postDone: postStepsDone(migrations.value, ranPostKeys.value),
    legacyUserCount: legacyUsers.value.length,
    unassignedLegacyUsers: legacyUsers.value.filter(row => !row.assigned_user).length,
    linksScanned: linkReport.value.scanned,
    brokenLinks: linkReport.value.broken,
}));

const stepState = (step) => {
    const key = (name, params) => t(`migrationDashboard.${name}`, params || {});

    switch (step.key) {
        case 'source':
            if (!step.stat.count) return key('stepSourceTodo');
            return step.stat.tested
                ? key('stepSourceTested', { count: step.stat.count })
                : key('stepSourceDone', { count: step.stat.count });
        case 'mappings':
            return step.stat.count
                ? key('stepMappingsDone', { count: step.stat.count })
                : key('stepMappingsTodo');
        case 'imports':
            if (!step.stat.total) return key('stepImportsTodo');
            return key('stepImportsProgress', { done: step.stat.done, total: step.stat.total });
        case 'post':
            if (step.blocked) return key('stepPostBlocked');
            return step.done ? key('stepPostDone') : key('stepPostTodo', { count: step.stat.count });
        case 'legacy':
            if (!step.stat.total) return key('stepLegacyEmpty');
            return step.stat.open
                ? key('stepLegacyTodo', { count: step.stat.open })
                : key('stepLegacyDone', { count: step.stat.total });
        case 'links':
            if (step.blocked) return key('stepLinksBlocked');
            if (!step.stat.scanned) return key('stepLinksTodo');
            return step.stat.broken
                ? key('stepLinksBroken', { count: step.stat.broken })
                : key('stepLinksDone');
        default:
            return '';
    }
};

const toggleGuide = () => {
    guideOpen.value = !guideOpen.value;
    try {
        localStorage.setItem(GUIDE_STORAGE_KEY, guideOpen.value ? '1' : '0');
    } catch (e) {
        // Private mode / blocked storage — the guide simply reopens next time.
    }
};

const getMigrationsForGroup = (groupKey) => {
    return sortByOrder(migrations.value.filter(m => m.group === groupKey));
};

const isGroupSelected = (groupKey) => {
    const groupMigrations = getMigrationsForGroup(groupKey);
    return groupMigrations.every(m => selectedMigrations.value.includes(m.key));
};

const isGroupPartiallySelected = (groupKey) => {
    const groupMigrations = getMigrationsForGroup(groupKey);
    const selectedCount = groupMigrations.filter(m => selectedMigrations.value.includes(m.key)).length;
    return selectedCount > 0 && selectedCount < groupMigrations.length;
};

// The chip next to a post-import step, from whichever run last reported it.
const getMigrationStatus = (key) => {
    for (const run of runs.value) {
        const migration = (run.status?.migrations || []).find(m => m.key === key);
        if (migration) return migration.status || null;
    }
    return null;
};

// Methods
const fetchMigrations = async () => {
    try {
        const response = await axios.get('/api/admin/migrations');
        migrations.value = response.data.migrations;
        groups.value = response.data.groups;
        importsRunFlag.value = response.data.imports_run ?? null;
        queueSync.value = !!response.data.queue_sync;
        linkReport.value = {
            scanned: !!response.data.links?.scanned,
            broken: response.data.links?.broken || 0,
        };

        // An import keeps running while this page is closed: pick every
        // batch that is still going back up, newest first.
        const active = response.data.activeBatches || [];
        if (active.length) {
            for (const batchId of [...active].reverse()) {
                if (!findRun(batchId)) addRun({ batchId });
            }
            startPolling();
        }
    } catch (error) {
        showSnackbar(t('migrationDashboard.failedToLoadMigrations'), 'error');
    }
};

// Counts behind the guide. Errors stay silent — a failing count must not
// bury the tab that could fix it.
const fetchOverview = async () => {
    const [sourcesRes, mappingsRes, legacyRes] = await Promise.allSettled([
        axios.get('/api/admin/migrations/sources'),
        axios.get('/api/admin/migrations/mappings'),
        axios.get('/api/admin/migrations/legacy-users'),
    ]);

    if (sourcesRes.status === 'fulfilled') sources.value = sourcesRes.value.data || [];
    if (mappingsRes.status === 'fulfilled') mappings.value = mappingsRes.value.data || [];
    if (legacyRes.status === 'fulfilled') legacyUsers.value = legacyRes.value.data?.legacyUsers || [];

    if (!tab.value) tab.value = sources.value.length ? 'mappings' : 'sources';
};

const fetchHistory = async () => {
    try {
        const response = await axios.get('/api/admin/migrations/history');
        history.value = response.data.batches;
    } catch (error) {
        console.error('Failed to load history:', error);
    }
};

const toggleGroup = (groupKey, selected) => {
    const groupMigrations = getMigrationsForGroup(groupKey);
    if (selected) {
        groupMigrations.forEach(m => {
            if (!selectedMigrations.value.includes(m.key)) {
                selectedMigrations.value.push(m.key);
            }
        });
    } else {
        selectedMigrations.value = selectedMigrations.value.filter(
            key => !groupMigrations.find(m => m.key === key)
        );
    }
};

const startMigrations = async () => {
    if (selectedMigrations.value.length === 0 || starting.value) return;

    starting.value = true;
    // The box goes up before the request is sent, not after it answers. With
    // the sync queue driver the import runs inside that request, so waiting
    // for it meant the box only ever appeared on a finished import.
    const run = addRun({
        label: t('migrationDashboard.postStepsTitle'),
        starting: true,
    });
    startPolling();

    try {
        const response = await axios.post('/api/admin/migrations/start', {
            migrations: selectedMigrations.value,
        });

        run.batchId = response.data.batchId;
        showSnackbar(t('migrationDashboard.migrationsStarted'));
    } catch (error) {
        run.starting = false;
        run.logs = [{
            type: 'error',
            message: error.response?.data?.error || error.message,
            timestamp: new Date().toISOString(),
        }];
        showSnackbar(t('migrationDashboard.failedToStartMigrations'), 'error');
    } finally {
        starting.value = false;
    }
};

const runAll = () => {
    if (starting.value) return;
    selectedMigrations.value = migrations.value.map(m => m.key);
    startMigrations();
};

const cancelRun = async (run) => {
    if (!run.batchId || run.cancelling) return;

    const stalled = isRunStalled(run.status, runNow.value);
    const ok = await dialog.confirm({
        title: stalled ? t('migrationDashboard.markStopped') : t('migrationDashboard.cancelBatchTitle'),
        content: stalled
            ? t('migrationDashboard.markStoppedConfirm', { count: minutesSinceUpdate(run.status, runNow.value) })
            : t('migrationDashboard.cancelBatchConfirm'),
        confirmationText: stalled ? t('migrationDashboard.markStopped') : t('migrationDashboard.cancelBatchTitle'),
        cancellationText: t('dialogs.confirm.close'),
        color: 'warning',
    });
    if (!ok) return;

    run.cancelling = true;
    try {
        await axios.post(`/api/admin/migrations/cancel/${run.batchId}`);
        showSnackbar(t('migrationDashboard.batchCancelled'));
        // Don't wait for the next poll to free the post-import buttons.
        await fetchRunStatus(run);
    } catch (error) {
        showSnackbar(t('migrationDashboard.failedToCancelBatch'), 'error');
    } finally {
        run.cancelling = false;
    }
};

const loadBatch = async (batchId) => {
    if (loadingBatchId.value !== null) return;
    loadingBatchId.value = batchId;

    const existing = findRun(batchId);
    const run = existing || addRun({ batchId });
    run.open = true;

    try {
        await fetchRunStatus(run);
        await fetchRunLogs(run);
    } finally {
        loadingBatchId.value = null;
    }
};

const startPolling = () => {
    if (pollingInterval.value) return;
    pollingInterval.value = setInterval(poll, 2000);
    poll();
};

const stopPolling = () => {
    if (pollingInterval.value) {
        clearInterval(pollingInterval.value);
        pollingInterval.value = null;
    }
};

// One tick for every run that is not finished yet.
const poll = async () => {
    runNow.value = Date.now();

    const pending = runs.value.filter(runIsPending);
    if (!pending.length) {
        stopPolling();
        return;
    }

    // A run we have no batch id for yet: the request that starts it is still
    // open, but its log row is already written, so the API can name it.
    if (pending.some(run => !run.batchId)) await adoptActiveBatches();

    // Every fifth tick (~10s): the mapping rows and the guide read their
    // state from the overview, so refresh it while an import is working.
    if (++pollTick % OVERVIEW_REFRESH_EVERY === 0) fetchOverview();

    await Promise.all(
        runs.value.filter(run => run.batchId && runIsPending(run)).map(run => fetchRunStatus(run))
    );
};

// Give every waiting box the batch it belongs to. Newest first from the API,
// and a box is only ever matched to a batch no other box holds.
const adoptActiveBatches = async () => {
    try {
        const { data } = await axios.get('/api/admin/migrations/active');
        const free = (data.batches || []).filter(batchId => !findRun(batchId));
        const waiting = runs.value.filter(run => !run.batchId);

        for (const run of waiting) {
            const batchId = free.shift();
            if (!batchId) break;
            run.batchId = batchId;
        }
    } catch (error) {
        // The next tick tries again.
    }
};

const fetchRunStatus = async (run) => {
    if (!run.batchId) return;

    try {
        const response = await axios.get(`/api/admin/migrations/status/${run.batchId}`);
        const prevStatus = run.status?.status;
        run.status = response.data;
        run.starting = false;

        // Remember which post-import steps we watched finish — the guide
        // uses it when the API reports no run state of its own.
        for (const migration of response.data.migrations || []) {
            if (migration.status === 'completed' && !ranPostKeys.value.includes(migration.key)) {
                ranPostKeys.value = [...ranPostKeys.value, migration.key];
            }
        }

        await fetchRunLogs(run);

        const done = response.data.status === 'completed' || response.data.status === 'completed_with_errors';
        if (done) {
            fetchHistory();
            fetchOverview();
            if (!anyRunActive.value) stopPolling();

            // Only announce a run we watched work: reopening a finished batch
            // from the history must not claim it just finished.
            if (prevStatus === 'running' || prevStatus === 'pending') {
                showSnackbar(
                    response.data.status === 'completed'
                        ? t('migrationDashboard.migrationsCompleted')
                        : t('migrationDashboard.migrationsCompletedWithErrors'),
                    response.data.status === 'completed' ? 'success' : 'warning',
                );
            }
        }
    } catch (error) {
        run.starting = false;
        console.error('Failed to fetch status:', error);
    }
};

// One run's output: either the step the filter names, or all of its steps
// merged in time order.
const fetchRunLogs = async (run) => {
    if (!run.batchId) return;

    const lines = async (migrationKey, prefix) => {
        try {
            const { data } = await axios.get(`/api/admin/migrations/logs/${run.batchId}/${migrationKey}`);
            return (data.logs || []).map(log => (prefix
                ? { ...log, message: `[${prefix}] ${log.message}` }
                : log));
        } catch (error) {
            return [];
        }
    };

    if (run.logFilter) {
        run.logs = await lines(run.logFilter, null);
        return;
    }

    const steps = run.status?.migrations || [];
    const all = (await Promise.all(
        steps.map(migration => lines(migration.key, steps.length > 1 ? migration.name : null))
    )).flat();

    all.sort((a, b) => new Date(a.timestamp) - new Date(b.timestamp));
    run.logs = all;
};

// Name what ran instead of counting it. An older payload carries no names,
// so the count stays as the fallback.
const batchTitle = (batch) => (batch?.names?.length
    ? batch.names.join(', ')
    : t('migrationDashboard.migrationsCount', { count: batch?.totalMigrations || 0 }));

const formatTimestamp = (timestamp) => {
    if (!timestamp) return '';
    const date = new Date(timestamp);
    return date.toLocaleTimeString();
};

const formatDate = (dateString) => {
    if (!dateString) return '';
    const date = new Date(dateString);
    return date.toLocaleString();
};

const showSnackbar = (text, color = 'success') => {
    snackbar.text = text;
    snackbar.color = color;
    snackbar.show = true;
};

const onNotify = ({ text, color = 'success' }) => showSnackbar(text, color);

// Archive imported forum content under a chosen category
const archiveCategory = ref('');
const archiveLockThreads = ref(true);
const archiving = ref(false);

const archiveForum = async () => {
    if (archiving.value) return;
    const ok = await dialog.confirm({
        title: t('migrationTool.forumArchive'),
        content: t('migrationTool.forumArchiveConfirm', { category: archiveCategory.value }),
        confirmationText: t('migrationTool.forumArchiveRun'),
        color: 'warning',
    });
    if (!ok) return;

    archiving.value = true;
    try {
        const { data } = await axios.post('/api/admin/migrations/forum/archive', {
            category: archiveCategory.value,
            lock_threads: archiveLockThreads.value,
        });
        showSnackbar(`${data.message} (${data.moved_categories} ${t('migrationTool.forumArchiveMoved')}, ${data.locked_threads} ${t('migrationTool.forumArchiveLocked')})`);
    } catch (e) {
        showSnackbar(e.response?.data?.message || e.message, 'error');
    } finally {
        archiving.value = false;
    }
};

// An import started from the Mappings tab reports itself in its own box above
// the tabs, so the tab does not change: the next import is started from the
// same list, with this one's progress, output and errors still on screen.
//
// The box goes up on the press of the button (onImportStarting), and the
// batch id arrives later (onImportRun) — the request that starts the import
// runs the import itself under the sync queue driver, so waiting for it to
// answer meant never seeing anything but a finished import.
const onImportStarting = (mapping) => {
    addRun({ label: mapping?.name || '', starting: true });
    startPolling();
};

const onImportRun = (batchId) => {
    // Hand the id to the box that is still waiting for one, unless polling
    // adopted this batch already.
    if (findRun(batchId)) return;

    const waiting = runs.value.find(run => !run.batchId);
    if (waiting) {
        waiting.batchId = batchId;
    } else {
        addRun({ batchId });
    }
    startPolling();
};

// The import could not be started at all: the box has to say so, not sit
// there waiting for a batch that will never exist.
const onImportFailed = (message) => {
    const waiting = runs.value.find(run => !run.batchId);
    if (!waiting) return;

    waiting.starting = false;
    waiting.logs = [{ type: 'error', message, timestamp: new Date().toISOString() }];
};

// Lifecycle
onMounted(() => {
    try {
        const stored = localStorage.getItem(GUIDE_STORAGE_KEY);
        if (stored !== null) guideOpen.value = stored === '1';
    } catch (e) {
        // Storage unavailable — keep the guide open.
    }
    fetchMigrations();
    fetchOverview();
    fetchHistory();
});

onUnmounted(() => {
    stopPolling();
});
</script>

<style scoped>
.guide-step {
    flex: 1 1 200px;
    min-width: 190px;
    padding-left: 12px;
    border-left: 3px solid rgba(var(--v-border-color), var(--v-border-opacity));
}

.guide-step--current {
    border-left-color: rgb(var(--v-theme-primary));
}

.guide-step--done {
    border-left-color: rgb(var(--v-theme-success));
}

.guide-step__state {
    min-height: 32px;
}

.migration-row--running {
    background: rgba(var(--v-theme-primary), 0.08);
}

.terminal {
    height: 100%;
    background: rgba(var(--v-theme-on-surface), 0.04);
    border-top: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    color: rgb(var(--v-theme-on-surface));
    font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
    font-size: 12px;
    line-height: 1.4;
    padding: 12px;
    overflow-y: auto;
    overflow-x: hidden;
}

/* Above the tabs the output is a window on the run, not the page: it has
   to leave the mapping list it was started from in view. */
.terminal--panel {
    height: 240px;
    border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    border-radius: 4px;
}

.terminal-empty {
    height: 100%;
}

/* A list subtitle clamps to one line; an error message needs all of it. */
.run-error {
    -webkit-line-clamp: unset;
    white-space: normal;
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

.mdi-spin {
    animation: spin 1s linear infinite;
}

@keyframes spin {
    from { transform: rotate(0deg); }
    to { transform: rotate(360deg); }
}
</style>
