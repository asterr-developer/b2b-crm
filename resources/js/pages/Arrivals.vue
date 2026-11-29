<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import StatusPill from '@/components/StatusPill.vue';
import { russianDate } from '@/lib/russianFormat';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

type Arrival = {id:number; allocation:number; title:string; company:string|null; assignee:string|null; arrival_on:string; departure_on:string; guests:number; notes:string|null; context:string; issues:string[]; changes:string[]; state:string; rooms:{id:number;name:string;property:string;count:number}[];payments:{kind:string;amount:number|string;due_on:string;paid:boolean}[];history:{action:string;at:string;name:string|null;details:{reason?:string}}[]};
const props = defineProps<{arrivals:{data:Arrival[];prev_page_url:string|null;next_page_url:string|null};period:string;canReview:boolean;canTransfer:boolean}>();
const periods = [{key:'today', label:'Сегодня'}, {key:'tomorrow', label:'Завтра'}, {key:'week', label:'7 дней'}];
const labels: Record<string,string> = {pending:'Ожидает передачи', changed:'Условия изменились', 'hotel.handoff_transferred':'Передана в размещение', 'hotel.handoff_accepted':'Принята', 'hotel.handoff_returned':'Возвращена на уточнение'};
const selected = ref<number|null>(null);
const decision = useForm({decision:'', reason:'', context:'', arrivals:true, period:props.period});
const time = new Intl.DateTimeFormat('ru-RU', {dateStyle:'short', timeStyle:'short', timeZone:'Europe/Moscow'});
const money = new Intl.NumberFormat('ru-RU', {style:'currency',currency:'RUB'});
function submit(row: Arrival, value:string) {
    if (decision.processing) return;
    selected.value = row.id;
    decision.decision = value;
    decision.context = row.context;
    decision.period = props.period;
    decision.patch(route('hospitality.handoff', {allocation:row.allocation}), {preserveScroll:true, onSuccess:()=>{ decision.reset('reason'); selected.value=null; }});
}
</script>

<template>
    <Head title="Очередь заездов" />
    <AppLayout :breadcrumbs="[{ title:'Размещение', href:'/hospitality' }, { title:'Очередь заездов', href:'/hospitality/arrivals' }]">
        <div class="moon-page space-y-4 p-4">
            <header class="moon-header"><h1 class="text-3xl font-semibold tracking-tight">Очередь заездов</h1></header>
            <nav class="flex flex-wrap gap-3" aria-label="Период заезда">
                <Link v-for="item in periods" :key="item.key" :href="route('hospitality.arrivals', {period:item.key})" :aria-current="period === item.key ? 'page' : undefined" class="moon-action">{{ item.label }}</Link>
            </nav>
            <p v-if="!arrivals.data.length" class="moon-panel p-4">На этот период подтверждённых заездов нет.</p>
            <article v-for="row in arrivals.data" :key="row.id" class="moon-panel grid gap-3 p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div><h2 class="text-lg font-semibold">{{ row.company ?? row.title }}</h2><p class="text-sm text-muted-foreground">{{ russianDate(row.arrival_on) }} - {{ russianDate(row.departure_on) }} · гостей {{ row.guests }} · {{ row.assignee ?? 'Без ответственного' }}</p></div>
                    <StatusPill :tone="row.state === 'hotel.handoff_accepted' ? 'success' : row.state === 'changed' || row.state === 'hotel.handoff_returned' ? 'danger' : 'info'">{{ labels[row.state] }}</StatusPill>
                </div>
                <ul v-if="row.issues.length" class="flex flex-wrap gap-2"><li v-for="issue in row.issues" :key="issue"><StatusPill tone="info">{{ issue }}</StatusPill></li></ul>
                <p v-if="row.changes.length" class="text-sm"><strong>Изменилось:</strong> {{ row.changes.join(', ') }}.</p>
                <details>
                    <summary>Условия брони</summary>
                    <ul class="mt-2 grid gap-1 text-sm"><li v-for="room in row.rooms" :key="room.id">{{ room.property }} · {{ room.name }} · номеров {{ room.count }}</li></ul>
                    <ul v-if="row.payments.length" class="mt-2 grid gap-1 text-sm"><li v-for="payment in row.payments" :key="payment.kind">{{ payment.kind === 'deposit' ? 'Аванс' : 'Остаток' }} · {{ money.format(Number(payment.amount)) }} · до {{ russianDate(payment.due_on) }} · {{ payment.paid ? 'Оплачено' : 'Ожидается' }}</li></ul>
                    <p v-if="row.notes" class="mt-2 whitespace-pre-wrap break-words text-sm">{{ row.notes }}</p>
                </details>
                <div class="flex flex-wrap items-center gap-3">
                    <Link :href="route('hospitality.group', {group:row.id})" class="moon-action">Карточка брони</Link>
                    <Link :href="route('hospitality.guests', {allocation:row.allocation})" class="moon-action">Список гостей</Link>
                    <button v-if="canTransfer && ['pending','changed','hotel.handoff_returned'].includes(row.state)" :disabled="decision.processing" @click="submit(row, 'transferred')">Передать в размещение</button>
                    <button v-if="canReview && row.state !== 'hotel.handoff_accepted'" :disabled="decision.processing" @click="submit(row, 'accepted')">Принять бронь</button>
                    <button v-if="canReview" type="button" class="secondary" :disabled="decision.processing" @click="selected = row.id; decision.clearErrors(); decision.decision = 'returned'; decision.reset('reason')">Вернуть на уточнение</button>
                </div>
                <form v-if="selected === row.id && decision.decision === 'returned'" class="flex flex-wrap items-end gap-2" @submit.prevent="submit(row, 'returned')">
                    <label>Причина возврата <input v-model="decision.reason" required maxlength="255" /></label>
                    <button :disabled="decision.processing">Вернуть бронь</button>
                </form>
                <p v-if="selected === row.id && decision.errors.decision" role="alert">{{ decision.errors.decision }}</p>
                <details v-if="row.history.length">
                    <summary>История передачи</summary>
                    <ul class="mt-2 grid gap-1 text-sm"><li v-for="(event,index) in row.history" :key="index">{{ time.format(new Date(event.at.replace(' ', 'T') + 'Z')) }} МСК · {{ labels[event.action] }} · {{ event.name ?? 'Сотрудник' }}<span v-if="event.details.reason"> · {{ event.details.reason }}</span></li></ul>
                </details>
            </article>
            <nav class="flex gap-4" aria-label="Страницы заездов"><Link v-if="arrivals.prev_page_url" :href="arrivals.prev_page_url" class="moon-action">Назад</Link><Link v-if="arrivals.next_page_url" :href="arrivals.next_page_url" class="moon-action">Далее</Link></nav>
        </div>
    </AppLayout>
</template>
