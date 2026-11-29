<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import StatusPill from '@/components/StatusPill.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

type Row = {id:number;deal_id:number;kind:string;resolved_at:string|null;resolution:string|null;name:string|null;details:{reasons:string[];received_amount:string;expected_amount:string;received_revision:number;expected_revision:number;reference:string;expected_reference:string|null}};
defineProps<{discrepancies:{data:Row[];prev_page_url:string|null;next_page_url:string|null}}>();
const active = ref<number|null>(null);
const decision = useForm({resolution:''});
function decide(row:Row) {
    decision.patch(route('hospitality.discrepancies.resolve',{entry:row.id}),{preserveScroll:true,onSuccess:()=>{active.value=null;decision.reset();}});
}
</script>
<template>
    <Head title="Сверка с ERP" />
    <AppLayout :breadcrumbs="[{title:'Размещение',href:'/hospitality'}, {title:'Сверка с ERP',href:'/hospitality/payment-discrepancies'}]">
        <div class="moon-page space-y-4 p-4">
            <header class="moon-header"><h1 class="text-3xl font-semibold tracking-tight">Расхождения по оплатам</h1><p class="text-muted-foreground">Сравните данные ERP с планом оплаты и зафиксируйте решение.</p></header>
            <p v-if="!discrepancies.data.length" class="moon-panel p-4">Расхождений пока нет.</p>
            <article v-for="row in discrepancies.data" :key="row.id" class="moon-panel grid gap-3 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-lg font-semibold"><Link :href="route('deals.show',{deal:row.deal_id})" class="underline">Сделка №{{ row.deal_id }}</Link> · {{ row.kind === 'deposit' ? 'Аванс' : 'Остаток' }}</h2><StatusPill :tone="row.resolved_at ? 'success' : 'danger'">{{ row.resolved_at ? 'Разобрано' : 'Требует разбора' }}</StatusPill></div>
                <p>{{ row.details.reasons.join(' · ') }}</p>
                <dl class="grid gap-2 text-sm sm:grid-cols-2"><div><dt>Получено из ERP</dt><dd>{{ row.details.received_amount }} ₽ · версия {{ row.details.received_revision }} · {{ row.details.reference }}</dd></div><div><dt>Ожидалось в CRM</dt><dd>{{ row.details.expected_amount }} ₽ · версия {{ row.details.expected_revision }}<span v-if="row.details.expected_reference"> · {{ row.details.expected_reference }}</span></dd></div></dl>
                <p v-if="row.resolved_at"><strong>{{ row.name ?? 'Руководитель' }}</strong> · {{ row.resolution }}</p>
                <form v-else-if="active === row.id" class="grid gap-2" @submit.prevent="decide(row)">
                    <label>Итог сверки <textarea v-model="decision.resolution" required maxlength="1000"></textarea></label>
                    <p v-if="decision.errors.resolution" role="alert">{{ decision.errors.resolution }}</p>
                    <button class="justify-self-start" :disabled="decision.processing">Закрыть расхождение</button>
                </form>
                <button v-else class="secondary justify-self-start" :disabled="decision.processing" @click="active=row.id;decision.reset();decision.clearErrors()">Зафиксировать решение</button>
            </article>
            <nav class="flex gap-4" aria-label="Страницы расхождений"><Link v-if="discrepancies.prev_page_url" :href="discrepancies.prev_page_url" class="moon-action">Назад</Link><Link v-if="discrepancies.next_page_url" :href="discrepancies.next_page_url" class="moon-action">Далее</Link></nav>
        </div>
    </AppLayout>
</template>
