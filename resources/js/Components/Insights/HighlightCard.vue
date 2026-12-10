<script setup>
import KpiReason from '@/Components/Insights/KpiReason.vue';

// A short titled list of KPIs on the Performance Insights page. The default
// slot writes each KPI's one-line detail: <template #default="{ row }">.
defineProps({
    icon:  { type: String, required: true },
    color: { type: String, default: 'indigo' },
    title: { type: String, required: true },
    rows:  { type: Array,  default: () => [] },
    empty: { type: String, default: 'Nothing to show.' },
});
</script>

<template>
    <v-card border elevation="0" rounded="lg" class="h-100">
        <div class="head">
            <v-icon size="16" :color="color">{{ icon }}</v-icon>
            <span>{{ title }}</span>
        </div>
        <v-divider />
        <div v-for="row in rows" :key="row.kpi_id" class="row">
            <div class="text-body-2 font-weight-medium">{{ row.name }}</div>
            <div class="text-caption text-medium-emphasis mt-1"><slot :row="row" /></div>
            <KpiReason v-if="row.reason" :reason="row.reason" compact />
        </div>
        <div v-if="!rows.length" class="empty">{{ empty }}</div>
    </v-card>
</template>

<style scoped>
.head { display: flex; align-items: center; gap: 8px; padding: 12px 16px; font-size: 14px; font-weight: 700; color: var(--tx-0f172a); }
.row { padding: 10px 16px; border-bottom: 1px solid var(--bd-f1f5f9); }
.row:last-child { border-bottom: none; }
.empty { padding: 24px 16px; color: var(--tx-64748b); font-size: 14px; text-align: center; }
</style>
