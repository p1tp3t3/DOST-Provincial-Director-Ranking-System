<template>
    <v-dialog :model-value="modelValue" max-width="640" scrollable @update:model-value="emit('update:modelValue', $event)">
        <v-card v-if="log" rounded="lg">
            <!-- Header -->
            <v-card-title class="pa-5 pb-3">
                <div class="d-flex align-center justify-space-between gap-3">
                    <div class="d-flex align-center gap-3 min-w-0">
                        <v-avatar :color="typeColor(log.type) + '-lighten-5'" rounded="lg" size="38">
                            <v-icon :color="typeColor(log.type)" size="19">{{ typeIcon(log.type) }}</v-icon>
                        </v-avatar>
                        <div class="min-w-0">
                            <div class="d-flex align-center gap-2">
                                <span class="text-subtitle-1 font-weight-bold">{{ typeLabel(log.type) }}</span>
                                <v-chip size="x-small" variant="tonal" :color="typeColor(log.type)">Log #{{ log.id }}</v-chip>
                            </div>
                            <div class="text-caption text-medium-emphasis">
                                {{ fullDate(log.created_at) }} · {{ relative(log.created_at) }}
                            </div>
                        </div>
                    </div>
                    <v-btn icon size="x-small" variant="text" aria-label="Close" @click="emit('update:modelValue', false)">
                        <v-icon size="16">mdi-close</v-icon>
                    </v-btn>
                </div>
            </v-card-title>
            <v-divider />

            <v-card-text class="pa-5">
                <div class="d-flex flex-column gap-5">

                    <!-- What happened -->
                    <div>
                        <div class="section-label mb-2">What happened</div>
                        <div class="text-body-1">{{ log.description }}</div>
                    </div>

                    <!-- What changed -->
                    <div v-if="changes.length">
                        <div class="d-flex align-center justify-space-between mb-2">
                            <div class="section-label">What changed</div>
                            <span class="text-caption text-medium-emphasis">{{ changes.length }} {{ changes.length === 1 ? 'change' : 'changes' }}</span>
                        </div>
                        <div class="changes border rounded-lg">
                            <v-table density="compact">
                                <thead>
                                    <tr>
                                        <th class="text-caption text-medium-emphasis">Item</th>
                                        <th class="text-caption text-medium-emphasis">Before</th>
                                        <th width="24"></th>
                                        <th class="text-caption text-medium-emphasis">After</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(c, i) in changes" :key="i">
                                        <td class="py-2">
                                            <div class="text-body-2">{{ c.item }}</div>
                                            <div v-if="c.field" class="text-caption text-medium-emphasis">{{ c.field }}</div>
                                        </td>
                                        <td class="text-body-2 value" :class="{ 'text-medium-emphasis font-italic': c.from === null }">
                                            {{ c.from ?? 'blank' }}
                                        </td>
                                        <td><v-icon size="14" class="text-medium-emphasis">mdi-arrow-right</v-icon></td>
                                        <td class="text-body-2 value font-weight-medium" :class="{ 'text-medium-emphasis font-italic': c.to === null }">
                                            {{ c.to ?? 'blank' }}
                                        </td>
                                    </tr>
                                </tbody>
                            </v-table>
                        </div>
                    </div>

                    <!-- Details -->
                    <div v-if="facts.length">
                        <div class="section-label mb-2">Details</div>
                        <div class="facts">
                            <div v-for="f in facts" :key="f.label">
                                <div class="text-caption text-medium-emphasis">{{ f.label }}</div>
                                <div class="text-body-2 font-weight-medium">{{ f.value }}</div>
                            </div>
                        </div>
                    </div>

                    <!-- Note -->
                    <div v-if="log.details?.note">
                        <div class="section-label mb-2">Note</div>
                        <div class="note text-body-2">{{ log.details.note }}</div>
                    </div>

                    <div v-if="log.summary_only && !isSession" class="d-flex align-start gap-2 text-caption text-medium-emphasis">
                        <v-icon size="14">mdi-information-outline</v-icon>
                        <span>This entry was recorded before the system kept the details of each action, so only its summary is available.</span>
                    </div>

                    <!-- Done by -->
                    <div>
                        <div class="section-label mb-2">Done by</div>
                        <div class="d-flex align-center gap-3 pa-3 border rounded-lg">
                            <v-avatar :color="roleColor(log.role) + '-lighten-5'" size="44" rounded="lg">
                                <v-img v-if="log.profile_picture" :src="`/profile-picture?filename=${encodeURIComponent(log.profile_picture)}`" cover />
                                <v-icon v-else :color="roleColor(log.role)" size="20">mdi-account-outline</v-icon>
                            </v-avatar>
                            <div class="flex-grow-1 min-w-0">
                                <div class="d-flex align-center gap-2 flex-wrap">
                                    <span class="text-body-2 font-weight-bold">{{ log.name || log.employee_id || log.email || 'Unknown' }}</span>
                                    <v-chip v-if="log.role" size="x-small" variant="tonal" :color="roleColor(log.role)">{{ roleLabel(log.role) }}</v-chip>
                                </div>
                                <div class="text-caption text-medium-emphasis text-truncate">
                                    {{ [log.employee_id, log.email].filter(Boolean).join(' · ') || '-' }}
                                </div>
                                <div v-if="log.province || log.region" class="text-caption text-medium-emphasis">
                                    {{ [log.province, log.region].filter(Boolean).join(', ') }}
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Done from (super admin only) -->
                    <div v-if="log.origin && (log.origin.ip_address || log.origin.device || log.origin.route)">
                        <div class="section-label mb-2">Done from</div>
                        <div class="facts">
                            <div>
                                <div class="text-caption text-medium-emphasis">IP address</div>
                                <div class="text-body-2 font-weight-medium value">{{ log.origin.ip_address ?? '-' }}</div>
                            </div>
                            <div>
                                <div class="text-caption text-medium-emphasis">Device</div>
                                <div class="text-body-2 font-weight-medium">{{ log.origin.device ?? '-' }}</div>
                            </div>
                            <div class="span-2">
                                <div class="text-caption text-medium-emphasis">Request</div>
                                <div class="text-body-2 font-weight-medium value text-break">{{ log.origin.route ?? '-' }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </v-card-text>

            <v-divider />
            <v-card-actions class="pa-4 gap-2">
                <v-btn variant="text" size="small" prepend-icon="mdi-chevron-left" :disabled="!hasPrev" @click="emit('prev')">Newer</v-btn>
                <v-spacer />
                <span v-if="position" class="text-caption text-medium-emphasis">{{ position }}</span>
                <v-spacer />
                <v-btn variant="text" size="small" append-icon="mdi-chevron-right" :disabled="!hasNext" @click="emit('next')">Older</v-btn>
            </v-card-actions>
        </v-card>
    </v-dialog>
</template>

<script setup>
import { computed, onBeforeUnmount, watch } from 'vue';
import { roleColor, roleLabel, sameType, typeColor, typeIcon, typeLabel } from '@/Data/activityLog';

const props = defineProps({
    modelValue: { type: Boolean, default: false },
    log:        { type: Object, default: null },
    hasPrev:    { type: Boolean, default: false },
    hasNext:    { type: Boolean, default: false },
    position:   { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'prev', 'next']);

const changes   = computed(() => props.log?.details?.changes ?? []);
const facts     = computed(() => props.log?.details?.facts ?? []);
const isSession = computed(() => sameType(props.log?.type, 'log in') || sameType(props.log?.type, 'log out'));

const fullDate = (dt) => dt ? new Date(dt).toLocaleString('en-PH', {
    weekday: 'short', month: 'long', day: 'numeric', year: 'numeric',
    hour: 'numeric', minute: '2-digit', second: '2-digit',
}) : '-';

const relative = (dt) => {
    if (!dt) return '';
    const seconds = (new Date(dt).getTime() - Date.now()) / 1000;
    const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
    const rtf = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size) return rtf.format(Math.round(seconds / size), unit);
    }
    return 'just now';
};

// Left and right arrows step through the entries while the dialog is open.
const onKey = (e) => {
    if (e.target?.closest?.('input, textarea, select')) return;
    if (e.key === 'ArrowLeft' && props.hasPrev) emit('prev');
    if (e.key === 'ArrowRight' && props.hasNext) emit('next');
};
watch(() => props.modelValue, (open) => {
    open ? window.addEventListener('keydown', onKey) : window.removeEventListener('keydown', onKey);
}, { immediate: true });
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<style scoped>
.section-label {
    text-transform: uppercase;
    letter-spacing: 0.05em;
    font-size: 0.6rem;
    font-weight: 600;
    color: rgba(var(--ink-rgb), 0.45);
}
.changes {
    max-height: 280px;
    overflow-y: auto;
}
.facts {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px 24px;
}
.facts .span-2 {
    grid-column: span 2;
}
.value {
    font-variant-numeric: tabular-nums;
    word-break: break-word;
}
.note {
    white-space: pre-line;
    border-left: 3px solid rgba(var(--v-theme-primary), 0.5);
    padding: 6px 12px;
    background: rgba(var(--v-theme-primary), 0.04);
    border-radius: 0 6px 6px 0;
}
.min-w-0 {
    min-width: 0;
}
</style>
