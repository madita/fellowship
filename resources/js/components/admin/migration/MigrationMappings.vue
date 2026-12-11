<template>
    <v-card>
        <v-card-title class="d-flex align-center justify-space-between text-subtitle-1 font-weight-medium">
            <span>{{ $t('migrationTool.mappings') }}</span>
            <div class="d-flex align-center flex-wrap ga-2">
                <v-btn size="small" variant="text" prepend-icon="mdi-download" :loading="exporting" :disabled="exporting" @click="exportMappings">
                    {{ $t('migrationTool.exportJson') }}
                </v-btn>
                <v-btn size="small" variant="text" prepend-icon="mdi-upload" @click="importDialog = true">
                    {{ $t('migrationTool.importJson') }}
                </v-btn>
                <v-btn color="primary" variant="tonal" size="small" prepend-icon="mdi-plus" @click="openEditor()">
                    {{ $t('migrationTool.addMapping') }}
                </v-btn>
            </div>
        </v-card-title>
        <v-card-text class="pa-0">
            <template v-if="mappings.length">
                <div class="text-caption text-medium-emphasis px-4 pb-2">{{ $t('migrationTool.mappingsIntro') }}</div>
                <!-- One block per import step: the steps run top to bottom. -->
                <div v-for="group in mappingGroups" :key="group.step">
                    <div class="d-flex align-center flex-wrap ga-2 px-4 pt-3 pb-1">
                        <v-avatar size="24" color="primary" variant="tonal">
                            <span class="text-caption font-weight-bold">{{ group.step }}</span>
                        </v-avatar>
                        <span class="text-subtitle-2">{{ stepTitle(group.step) }}</span>
                        <v-chip size="x-small" variant="tonal">
                            {{ $t('migrationTool.stepMappingCount', { count: group.rows.length }) }}
                        </v-chip>
                        <v-spacer />
                        <!-- The step as commands. Imports run one at a time here,
                             and several in a row outlive a browser request, so a
                             whole step belongs in a shell. -->
                        <v-btn
                            size="small"
                            variant="text"
                            prepend-icon="mdi-console-line"
                            @click="copyStepCli(group)"
                        >
                            {{ $t('migrationTool.copyStepCli') }}
                        </v-btn>
                    </div>
                    <v-table density="comfortable">
                        <thead>
                            <tr>
                                <th>{{ $t('common.name') }}</th>
                                <th>{{ $t('migrationTool.source') }}</th>
                                <th>{{ $t('migrationTool.mappingFlow') }}</th>
                                <th>{{ $t('migrationTool.lastRun') }}</th>
                                <th class="text-right">{{ $t('common.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in group.rows" :key="row.mapping.id">
                                <td>
                                    <div>{{ row.mapping.name }}</div>
                                    <div v-if="row.blocked" class="text-caption text-warning">
                                        <v-icon size="x-small" class="me-1">mdi-alert-outline</v-icon>{{ row.blockedText }}
                                    </div>
                                    <div v-if="row.heavy" class="text-caption text-medium-emphasis">
                                        <v-icon size="x-small" class="me-1">mdi-console</v-icon>{{ $t('migrationTool.heavyHint') }}
                                    </div>
                                </td>
                                <td>{{ row.mapping.source?.name }}</td>
                                <td class="text-caption">
                                    <code>{{ row.mapping.source_table }}</code>
                                    <v-icon size="x-small" class="mx-1">mdi-arrow-right</v-icon>
                                    <v-chip size="x-small" variant="tonal" color="primary">{{ targetLabel(row.mapping.target) }}</v-chip>
                                    <div v-if="row.hint" class="text-caption text-medium-emphasis mt-1 mapping-hint">{{ row.hint }}</div>
                                </td>
                                <td>
                                    <v-chip
                                        :color="row.chip.color"
                                        :prepend-icon="row.chip.icon"
                                        variant="tonal"
                                        size="small"
                                    >
                                        {{ row.chip.label }}
                                    </v-chip>
                                </td>
                                <td class="text-right text-no-wrap">
                                    <v-btn
                                        v-if="row.heavy"
                                        icon size="small" variant="text"
                                        :title="$t('migrationTool.copyCli')"
                                        @click="copyCli(row.mapping)"
                                    >
                                        <v-icon size="small">mdi-console-line</v-icon>
                                    </v-btn>
                                    <v-btn
                                        icon size="small" variant="text"
                                        :title="row.blocked ? row.blockedText : $t('migrationTool.runImport')"
                                        :loading="runningId === row.mapping.id"
                                        :color="row.blocked ? 'warning' : 'success'"
                                        :disabled="rowBusy"
                                        @click="run(row.mapping)"
                                    >
                                        <v-icon size="small">mdi-play</v-icon>
                                    </v-btn>
                                    <v-btn icon size="small" variant="text" :disabled="rowBusy" @click="openEditor(row.mapping)">
                                        <v-icon size="small">mdi-pencil</v-icon>
                                    </v-btn>
                                    <v-btn
                                        icon size="small" variant="text" color="error"
                                        :loading="deletingId === row.mapping.id"
                                        :disabled="rowBusy"
                                        @click="deleteMapping(row.mapping)"
                                    >
                                        <v-icon size="small">mdi-delete</v-icon>
                                    </v-btn>
                                </td>
                            </tr>
                        </tbody>
                    </v-table>
                </div>
            </template>
            <empty-state v-else compact icon="mdi-swap-horizontal" :title="$t('migrationTool.noMappings')" />
        </v-card-text>

        <!-- Import JSON dialog -->
        <v-dialog v-model="importDialog" max-width="600">
            <v-card>
                <v-card-title class="text-h6">{{ $t('migrationTool.importJson') }}</v-card-title>
                <v-divider />
                <v-card-text>
                    <div class="text-caption text-medium-emphasis mb-2">{{ $t('migrationTool.importHint') }}</div>
                    <v-textarea
                        v-model="importText"
                        rows="12"
                        density="compact"
                        placeholder='{ "mappings": [ … ] }'
                        hide-details
                        class="import-textarea"
                    />
                    <v-alert v-if="importErrors.length" type="warning" density="compact" class="mt-2">
                        <div v-for="(err, i) in importErrors" :key="i">{{ err }}</div>
                    </v-alert>
                </v-card-text>
                <v-card-actions>
                    <v-spacer />
                    <v-btn variant="text" :disabled="importing" @click="importDialog = false">{{ $t('common.cancel') }}</v-btn>
                    <v-btn color="primary" variant="flat" :loading="importing" :disabled="!importText.trim() || importing" @click="doImport">
                        {{ $t('migrationTool.importJson') }}
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <!-- Mapping editor dialog -->
        <v-dialog v-model="editor" max-width="900" scrollable>
            <v-card>
                <v-card-title class="text-h6">
                    {{ editing ? $t('migrationTool.editMapping') : $t('migrationTool.addMapping') }}
                </v-card-title>
                <v-divider />
                <v-card-text>
                    <v-row dense>
                        <v-col cols="12" md="3">
                            <v-text-field v-model="form.name" :label="$t('common.name')" density="compact" />
                        </v-col>
                        <v-col cols="12" md="3">
                            <v-select
                                v-model="form.migration_source_id"
                                :items="sources"
                                item-title="name"
                                item-value="id"
                                :label="$t('migrationTool.source')"
                                density="compact"
                                @update:model-value="onSourceChanged"
                            />
                        </v-col>
                        <v-col cols="12" md="3">
                            <v-select
                                v-model="form.target"
                                :items="targets"
                                item-title="label"
                                item-value="key"
                                :label="$t('migrationTool.target')"
                                density="compact"
                                @update:model-value="onTargetChanged"
                            />
                        </v-col>
                        <v-col cols="12" md="3">
                            <v-text-field
                                v-model="form.options.locale"
                                :label="$t('migrationTool.contentLocale')"
                                :hint="$t('migrationTool.contentLocaleHint')"
                                persistent-hint
                                placeholder="de"
                                density="compact"
                            />
                        </v-col>
                    </v-row>

                    <v-select
                        v-model="form.source_table"
                        :items="tables"
                        :label="$t('migrationTool.sourceTable')"
                        :loading="loadingTables"
                        :disabled="!form.migration_source_id"
                        density="compact"
                        class="mb-1"
                        @update:model-value="onTableChanged"
                    />
                    <div v-if="rowCount !== null" class="text-caption text-medium-emphasis mb-3">
                        {{ $t('migrationTool.rowsInTable', { count: rowCount }) }}
                    </div>

                    <!-- Joins (relations) -->
                    <template v-if="form.source_table">
                        <div class="d-flex align-center mb-1">
                            <span class="text-subtitle-2">{{ $t('migrationTool.joins') }}</span>
                            <v-btn size="x-small" variant="text" color="primary" prepend-icon="mdi-plus" class="ms-2" @click="addJoin">
                                {{ $t('migrationTool.addJoin') }}
                            </v-btn>
                        </div>
                        <div v-if="!form.options.joins.length" class="text-caption text-medium-emphasis mb-3">
                            {{ $t('migrationTool.joinsHint') }}
                        </div>
                        <v-row v-for="(join, index) in form.options.joins" :key="`join-${index}`" dense class="align-center">
                            <v-col cols="6" md="2">
                                <v-select
                                    v-model="join.type"
                                    :items="joinTypes"
                                    :label="$t('migrationTool.joinType')"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="6" md="3">
                                <v-select
                                    v-model="join.table"
                                    :items="tables"
                                    :label="$t('migrationTool.joinTable')"
                                    hide-details density="compact"
                                    @update:model-value="loadJoinColumns(join.table)"
                                />
                            </v-col>
                            <v-col cols="5" md="3">
                                <v-text-field
                                    v-model="join.first"
                                    :label="$t('migrationTool.joinFirst')"
                                    :placeholder="`${join.table || 'table'}.column`"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="2" md="1">
                                <v-select
                                    v-model="join.operator"
                                    :items="operators"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="5" md="2">
                                <v-text-field
                                    v-model="join.second"
                                    :label="$t('migrationTool.joinSecond')"
                                    :placeholder="`${form.source_table}.column`"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="12" md="1" class="text-right">
                                <v-btn icon size="small" variant="text" color="error" @click="form.options.joins.splice(index, 1)">
                                    <v-icon size="small">mdi-close</v-icon>
                                </v-btn>
                            </v-col>
                        </v-row>

                        <!-- Row filters -->
                        <div class="d-flex align-center mb-1 mt-2">
                            <span class="text-subtitle-2">{{ $t('migrationTool.filters') }}</span>
                            <v-btn size="x-small" variant="text" color="primary" prepend-icon="mdi-plus" class="ms-2" @click="addFilter">
                                {{ $t('migrationTool.addFilter') }}
                            </v-btn>
                        </div>
                        <div v-if="!form.options.wheres.length" class="text-caption text-medium-emphasis mb-3">
                            {{ $t('migrationTool.filtersHint') }}
                        </div>
                        <v-row v-for="(where, index) in form.options.wheres" :key="`where-${index}`" dense class="align-center">
                            <v-col cols="5" md="4">
                                <v-text-field
                                    v-model="where.column"
                                    :label="$t('migrationTool.filterColumn')"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="2" md="2">
                                <v-select
                                    v-model="where.operator"
                                    :items="operators"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="5" md="5">
                                <v-text-field
                                    v-model="where.value"
                                    :label="$t('migrationTool.filterValue')"
                                    hide-details density="compact"
                                />
                            </v-col>
                            <v-col cols="12" md="1" class="text-right">
                                <v-btn icon size="small" variant="text" color="error" @click="form.options.wheres.splice(index, 1)">
                                    <v-icon size="small">mdi-close</v-icon>
                                </v-btn>
                            </v-col>
                        </v-row>
                        <div class="mb-3" />
                    </template>

                    <!-- Field mapping grid -->
                    <template v-if="currentTarget && form.source_table">
                        <div class="text-subtitle-2 mb-2">{{ $t('migrationTool.fieldMapping') }}</div>
                        <v-table density="compact" class="mapping-grid mb-3">
                            <thead>
                                <tr>
                                    <th style="width: 20%">{{ $t('migrationTool.targetField') }}</th>
                                    <th style="width: 22%">{{ $t('migrationTool.sourceColumn') }}</th>
                                    <th style="width: 14%">{{ $t('migrationTool.transform') }}</th>
                                    <th style="width: 12%">{{ $t('migrationTool.format') }}</th>
                                    <th style="width: 16%">{{ $t('migrationTool.template') }}</th>
                                    <th style="width: 16%">{{ $t('migrationTool.defaultValue') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="field in currentTarget.fields" :key="field.key">
                                    <td>
                                        <strong>{{ field.label }}</strong>
                                        <span v-if="field.required" class="text-error">*</span>
                                        <div v-if="field.hint" class="text-caption text-medium-emphasis">{{ field.hint }}</div>
                                    </td>
                                    <td>
                                        <v-select
                                            v-model="form.field_map[field.key].source"
                                            :items="columnItems"
                                            :loading="loadingColumns"
                                            clearable
                                            hide-details
                                            density="compact"
                                        />
                                        <div v-if="sampleFor(form.field_map[field.key].source)" class="text-caption text-medium-emphasis text-truncate" style="max-width: 220px;">
                                            {{ $t('migrationTool.sample') }}: {{ sampleFor(form.field_map[field.key].source) }}
                                        </div>
                                    </td>
                                    <td>
                                        <v-select
                                            v-model="form.field_map[field.key].transform"
                                            :items="transforms"
                                            hide-details
                                            density="compact"
                                        />
                                    </td>
                                    <td>
                                        <v-text-field
                                            v-model="form.field_map[field.key].format"
                                            :disabled="!['date', 'time', 'datetime'].includes(form.field_map[field.key].transform)"
                                            placeholder="Ymd"
                                            hide-details
                                            density="compact"
                                        />
                                    </td>
                                    <td>
                                        <v-text-field
                                            v-model="form.field_map[field.key].template"
                                            :placeholder="$t('migrationTool.templatePlaceholder')"
                                            hide-details
                                            density="compact"
                                        />
                                    </td>
                                    <td>
                                        <v-text-field
                                            v-model="form.field_map[field.key].default"
                                            hide-details
                                            density="compact"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </v-table>
                    </template>

                    <!-- Preview -->
                    <template v-if="preview">
                        <div class="text-subtitle-2 mb-1">
                            {{ $t('migrationTool.previewTitle', { total: preview.total }) }}
                        </div>
                        <v-table density="compact" class="preview-table">
                            <thead>
                                <tr>
                                    <th v-for="field in currentTarget.fields" :key="field.key">{{ field.key }}</th>
                                    <th>{{ $t('migrationTool.issues') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(row, i) in preview.rows" :key="i" :class="{ 'bg-error-row': row.errors.length }">
                                    <td v-for="field in currentTarget.fields" :key="field.key" class="text-caption">
                                        {{ displayValue(row.mapped[field.key]) }}
                                    </td>
                                    <td class="text-caption text-error">{{ row.errors.join('; ') }}</td>
                                </tr>
                            </tbody>
                        </v-table>
                    </template>
                </v-card-text>
                <v-card-actions>
                    <v-btn
                        variant="tonal"
                        prepend-icon="mdi-eye-outline"
                        :loading="previewing"
                        :disabled="!canSave || saving || previewing"
                        @click="doPreview"
                    >
                        {{ $t('migrationTool.preview') }}
                    </v-btn>
                    <v-spacer />
                    <v-btn variant="text" :disabled="saving || previewing" @click="editor = false">{{ $t('common.cancel') }}</v-btn>
                    <v-btn color="primary" variant="flat" :loading="saving && !previewing" :disabled="!canSave || saving || previewing" @click="save">{{ $t('common.save') }}</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </v-card>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import axios from 'axios';
import { useDialog } from '@/composables/useDialog.js';
import EmptyState from '../../common/EmptyState.vue';
import {
    groupMappingsByStep,
    missingPrerequisites,
    isHeavyMapping,
    runChip,
    cliCommandFor,
    cliCommandsFor,
} from '@/utils/migrationGuide.js';
import { copyText } from '@/utils/clipboard.js';

const { t, te } = useI18n();
const dialog = useDialog();
const emit = defineEmits(['notify', 'run-starting', 'run', 'run-failed', 'changed']);

const mappings = ref([]);
const sources = ref([]);
const targets = ref([]);
const transforms = ref(['none']);
const tables = ref([]);
const columns = ref([]);
const sample = ref({});
const rowCount = ref(null);
const joinColumns = ref({});
const joinSamples = ref({});

const joinTypes = ['left', 'inner'];
const operators = ['=', '!=', '<', '>', '<=', '>=', 'like'];

const editor = ref(false);
const editing = ref(null);
const importDialog = ref(false);
const importText = ref('');
const importErrors = ref([]);
const importing = ref(false);
const saving = ref(false);
const previewing = ref(false);
const runningId = ref(null);
const deletingId = ref(null);
const exporting = ref(false);
const loadingTables = ref(false);
const loadingColumns = ref(false);
const preview = ref(null);

const rowBusy = computed(() => runningId.value !== null || deletingId.value !== null);

const emptyForm = () => ({
    name: '', migration_source_id: null, target: null, source_table: null,
    field_map: {}, options: { joins: [], wheres: [], locale: '' },
});

const form = ref(emptyForm());

const currentTarget = computed(() => targets.value.find(target => target.key === form.value.target));
const activeJoinTables = computed(() =>
    form.value.options.joins.map(join => join.table).filter(Boolean)
);
const columnItems = computed(() => {
    const items = columns.value.map(column => ({ title: `${column.name} (${column.type || '?'})`, value: column.name }));
    for (const table of activeJoinTables.value) {
        for (const column of joinColumns.value[table] || []) {
            if (!items.some(item => item.value === column.name)) {
                items.push({ title: `${column.name} (${table})`, value: column.name });
            }
        }
    }
    return items;
});
const canSave = computed(() =>
    form.value.name && form.value.migration_source_id && form.value.target && form.value.source_table
);

const targetLabel = (key) => targets.value.find(target => target.key === key)?.label || key;

// What the "last run" chip reads: the state, plus the date for runs that
// are over.
const chipLabel = (chip) => {
    const base = t(`migrationTool.${chip.key}`, { ...chip.params });
    const finished = ['completed', 'completedWithErrors', 'failed', 'stopped'].includes(chip.state);
    if (!finished || !chip.date) return base;

    return t('migrationTool.lastRunOn', { text: base, date: new Date(chip.date).toLocaleDateString() });
};

// Mappings grouped into the import steps, each row carrying everything it
// needs to explain itself: the target hint, its last run, whether another
// import has to go first and whether the table is too big for the button.
const mappingGroups = computed(() =>
    groupMappingsByStep(mappings.value, targets.value).map(group => ({
        step: group.step,
        rows: group.mappings.map(mapping => {
            const target = targets.value.find(item => item.key === mapping.target);
            const missing = missingPrerequisites(mapping, targets.value, mappings.value);
            const chip = runChip(mapping);

            return {
                mapping,
                hint: target?.hint || '',
                heavy: isHeavyMapping(mapping, target),
                blocked: missing.length > 0,
                blockedText: missing.length
                    ? t('migrationTool.prereqBlocked', { targets: missing.map(item => item.label).join(', ') })
                    : '',
                chip: { ...chip, label: chipLabel(chip) },
            };
        }),
    }))
);

// A name for the step where we have one, "Step N" otherwise.
const stepTitle = (step) => {
    const key = `migrationTool.mappingStep${step}`;
    return te(key) ? t(key) : t('migrationTool.mappingStepFallback', { step });
};

// Big tables belong on the command line — the dashboard request can time out.
const copyCli = async (mapping) => {
    const command = cliCommandFor(mapping);
    if (await copyText(command)) {
        emit('notify', { text: t('migrationTool.cliCopied') });
        return;
    }
    // Copying is barred here (no clipboard permission, or an origin the
    // browser does not call secure), so put the command somewhere the user
    // can select it instead of hiding it in a toast that fades.
    await dialog.warning(t('migrationTool.cliCopyFailed', { command }));
};
// Every import in this step, one command per line, to run back to back.
const copyStepCli = async (group) => {
    const commands = cliCommandsFor(group.rows.map(row => row.mapping));
    if (await copyText(commands)) {
        emit('notify', { text: t('migrationTool.cliStepCopied', { count: group.rows.length }) });
        return;
    }
    await dialog.warning(t('migrationTool.cliCopyFailed', { command: commands }));
};

const sampleFor = (column) => {
    if (!column) return null;
    if (sample.value && sample.value[column] !== undefined) return sample.value[column];
    for (const table of activeJoinTables.value) {
        const joined = joinSamples.value[table];
        if (joined && joined[column] !== undefined) return joined[column];
    }
    return null;
};
const displayValue = (value) => {
    if (value === null || value === undefined) return '—';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
};

const fetchAll = async () => {
    try {
        const [mappingsRes, sourcesRes, targetsRes] = await Promise.all([
            axios.get('/api/admin/migrations/mappings'),
            axios.get('/api/admin/migrations/sources'),
            axios.get('/api/admin/migrations/targets'),
        ]);
        mappings.value = mappingsRes.data;
        sources.value = sourcesRes.data;
        targets.value = targetsRes.data.targets;
        transforms.value = targetsRes.data.transforms;
    } catch (e) {
        emit('notify', { text: t('migrationTool.loadFailed'), color: 'error' });
    }
};

const ensureFieldMap = () => {
    const map = {};
    for (const field of currentTarget.value?.fields || []) {
        map[field.key] = {
            source: null,
            transform: 'none',
            format: '',
            template: '',
            default: '',
            ...(form.value.field_map[field.key] || {}),
        };
    }
    form.value.field_map = map;
};

const openEditor = async (mapping = null) => {
    editing.value = mapping;
    preview.value = null;
    rowCount.value = null;
    tables.value = [];
    columns.value = [];
    sample.value = {};

    joinColumns.value = {};
    joinSamples.value = {};

    form.value = mapping
        ? {
            name: mapping.name,
            migration_source_id: mapping.migration_source_id,
            target: mapping.target,
            source_table: mapping.source_table,
            field_map: JSON.parse(JSON.stringify(mapping.field_map || {})),
            options: {
                joins: JSON.parse(JSON.stringify(mapping.options?.joins || [])),
                wheres: JSON.parse(JSON.stringify(mapping.options?.wheres || [])),
                locale: mapping.options?.locale || '',
            },
        }
        : emptyForm();

    ensureFieldMap();
    editor.value = true;

    if (mapping) {
        await loadTables();
        await loadColumns();
        await Promise.all(form.value.options.joins.map(join => loadJoinColumns(join.table)));
    }
};

const addJoin = () => {
    form.value.options.joins.push({ type: 'left', table: null, first: '', operator: '=', second: '' });
};

const addFilter = () => {
    form.value.options.wheres.push({ column: '', operator: '=', value: '' });
};

const loadJoinColumns = async (table) => {
    if (!table || !form.value.migration_source_id || joinColumns.value[table]) return;
    try {
        const { data } = await axios.get(
            `/api/admin/migrations/sources/${form.value.migration_source_id}/tables/${encodeURIComponent(table)}/columns`
        );
        joinColumns.value = { ...joinColumns.value, [table]: data.columns };
        joinSamples.value = { ...joinSamples.value, [table]: data.sample || {} };
    } catch (e) {
        dialog.requestError(e);
    }
};

const onSourceChanged = async () => {
    form.value.source_table = null;
    form.value.options.joins = [];
    form.value.options.wheres = [];
    columns.value = [];
    joinColumns.value = {};
    joinSamples.value = {};
    await loadTables();
};

const onTargetChanged = () => {
    ensureFieldMap();
    preview.value = null;
};

const onTableChanged = async () => {
    preview.value = null;
    await loadColumns();
};

const loadTables = async () => {
    if (!form.value.migration_source_id) return;
    loadingTables.value = true;
    try {
        const { data } = await axios.get(`/api/admin/migrations/sources/${form.value.migration_source_id}/tables`);
        tables.value = data.tables;
    } catch (e) {
        dialog.requestError(e);
    } finally {
        loadingTables.value = false;
    }
};

const loadColumns = async () => {
    if (!form.value.migration_source_id || !form.value.source_table) return;
    loadingColumns.value = true;
    try {
        const { data } = await axios.get(
            `/api/admin/migrations/sources/${form.value.migration_source_id}/tables/${encodeURIComponent(form.value.source_table)}/columns`
        );
        columns.value = data.columns;
        sample.value = data.sample || {};
        rowCount.value = data.rowCount ?? null;
    } catch (e) {
        dialog.requestError(e);
    } finally {
        loadingColumns.value = false;
    }
};

const cleanedForm = () => ({
    ...form.value,
    options: {
        joins: form.value.options.joins
            .filter(join => join.table && join.first && join.second)
            .map(join => ({ ...join, operator: join.operator || '=' })),
        wheres: form.value.options.wheres
            .filter(where => where.column)
            .map(where => ({ ...where, operator: where.operator || '=', value: where.value ?? '' })),
        ...(form.value.options.locale ? { locale: form.value.options.locale } : {}),
    },
    field_map: Object.fromEntries(
        Object.entries(form.value.field_map).map(([key, spec]) => {
            const cleaned = { ...spec };
            if (!cleaned.source) delete cleaned.source;
            if (!cleaned.format) delete cleaned.format;
            if (!cleaned.template) delete cleaned.template;
            if (cleaned.default === '' || cleaned.default === null) delete cleaned.default;
            if (!cleaned.transform || cleaned.transform === 'none') delete cleaned.transform;
            return [key, cleaned];
        })
    ),
});

const save = async () => {
    if (saving.value) return false;
    saving.value = true;
    try {
        if (editing.value) {
            await axios.patch(`/api/admin/migrations/mappings/${editing.value.id}`, cleanedForm());
        } else {
            const { data } = await axios.post('/api/admin/migrations/mappings', cleanedForm());
            editing.value = data;
        }
        await fetchAll();
        emit('changed');
        emit('notify', { text: t('migrationTool.mappingSaved') });
        return true;
    } catch (e) {
        dialog.requestError(e);
        return false;
    } finally {
        saving.value = false;
    }
};

const doPreview = async () => {
    if (previewing.value || saving.value) return;
    previewing.value = true;
    try {
        // Preview runs against the saved state — persist first.
        const saved = await save();
        if (!saved || !editing.value) return;
        const { data } = await axios.post(`/api/admin/migrations/mappings/${editing.value.id}/preview`);
        preview.value = data;
    } catch (e) {
        dialog.requestError(e);
    } finally {
        previewing.value = false;
    }
};

const run = async (mapping) => {
    if (rowBusy.value) return;
    // The rows find each other by legacy id, so running an import before its
    // prerequisite can produce orphans. That is a warning, not a wall: the data
    // may have been imported earlier, through the CLI, or from a mapping that no
    // longer exists, and only the person running it can tell.
    const missing = missingPrerequisites(mapping, targets.value, mappings.value);
    const ok = await dialog.confirm({
        title: t('migrationTool.runImport'),
        content: missing.length
            ? t('migrationTool.confirmRunBlocked', {
                name: mapping.name,
                targets: missing.map(item => item.label).join(', '),
            })
            : t('migrationTool.confirmRun', { name: mapping.name }),
        confirmationText: t('migrationTool.runImport'),
        color: missing.length ? 'warning' : 'primary',
    });
    if (!ok) return;
    runningId.value = mapping.id;
    // Say the import is starting before asking for it. The request that starts
    // it can hold on for as long as the import takes, and the run has to be
    // on screen for all of that, not only once it is over.
    emit('run-starting', mapping);
    try {
        const { data } = await axios.post(`/api/admin/migrations/mappings/${mapping.id}/run`);
        emit('run', data.batchId);
        emit('notify', { text: t('migrationTool.importStarted') });
        await fetchAll();
        emit('changed');
    } catch (e) {
        const message = e.response?.data?.message || e.message;
        emit('run-failed', message);
        emit('notify', { text: message, color: 'error' });
    } finally {
        runningId.value = null;
    }
};

const exportMappings = async () => {
    if (exporting.value) return;
    exporting.value = true;
    try {
        const { data } = await axios.get('/api/admin/migrations/mappings/export');
        const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'migration-mappings.json';
        link.click();
        URL.revokeObjectURL(link.href);
    } catch (e) {
        emit('notify', { text: e.response?.data?.message || e.message, color: 'error' });
    } finally {
        exporting.value = false;
    }
};

const doImport = async () => {
    if (importing.value) return;
    importErrors.value = [];
    let payload;
    try {
        payload = JSON.parse(importText.value);
    } catch (e) {
        importErrors.value = [t('migrationTool.invalidJson')];
        return;
    }

    importing.value = true;
    try {
        const { data } = await axios.post('/api/admin/migrations/mappings/import', payload);
        importErrors.value = data.errors || [];
        await fetchAll();
        emit('changed');
        emit('notify', { text: t('migrationTool.importResult', { created: data.created, updated: data.updated }) });
        if (!importErrors.value.length) {
            importDialog.value = false;
            importText.value = '';
        }
    } catch (e) {
        if (e.response?.data?.errors?.length) {
            importErrors.value = e.response.data.errors;
        } else {
            dialog.requestError(e);
        }
    } finally {
        importing.value = false;
    }
};

const deleteMapping = async (mapping) => {
    if (rowBusy.value) return;
    const ok = await dialog.confirmDelete(t('migrationTool.confirmDeleteMapping', { name: mapping.name }));
    if (!ok) return;
    deletingId.value = mapping.id;
    try {
        await axios.delete(`/api/admin/migrations/mappings/${mapping.id}`);
        await fetchAll();
        emit('changed');
    } catch (e) {
        emit('notify', { text: e.response?.data?.message || e.message, color: 'error' });
    } finally {
        deletingId.value = null;
    }
};

onMounted(fetchAll);

defineExpose({ fetchAll });
</script>

<style scoped>
.mapping-grid :deep(td) {
    padding-top: 6px;
    padding-bottom: 6px;
    vertical-align: top;
}

.mapping-hint {
    max-width: 320px;
}

.preview-table {
    max-height: 260px;
    overflow-y: auto;
}

.bg-error-row {
    background: rgba(var(--v-theme-error), 0.06);
}
</style>
