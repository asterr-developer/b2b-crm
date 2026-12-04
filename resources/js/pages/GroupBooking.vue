<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { russianDate } from '@/lib/russianFormat';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    booking: {
        id: number;
        title: string;
        arrival_on: string | null;
        departure_on: string | null;
        guests: number | null;
        notes: string | null;
        company: { name: string } | null;
        contact: { name: string } | null;
        assignee: { name: string } | null;
    };
    dealId: number | null;
    today: string;
    generatedAt: string;
    positions: {
        id: number;
        name: string;
        property: string;
        rooms: number;
        status: string;
        arrival_on: string;
        departure_on: string;
        expires_at: string | null;
        confirmed_proposal_id: number | null;
    }[];
    payments: { kind: string; amount: string | number; due_on: string; paid_at: string | null }[];
    guestList: { allocation: number; count: number } | null;
    archivedGuestLists: { allocation: number; arrival_on: string; departure_on: string }[];
    handoff: { action: string; created_at: string; name: string | null }[];
}>();
const money = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB' });
const dateTime = new Intl.DateTimeFormat('ru-RU', { dateStyle: 'short', timeStyle: 'short' });
const status: Record<string, string> = { booked: 'Подтверждена', held: 'В резерве', expired: 'Истекла', released: 'Снята', cancelled: 'Отменена' };
const events: Record<string, string> = {
    'hotel.handoff_transferred': 'Передано в размещение',
    'hotel.handoff_accepted': 'Принято размещением',
    'hotel.handoff_returned': 'Возвращено на уточнение',
};
const active = computed(() =>
    props.positions.filter(
        (row) =>
            row.departure_on > props.today &&
            (row.status === 'booked' || (row.status === 'held' && row.expires_at && new Date(row.expires_at) > new Date(props.generatedAt))),
    ),
);
const overdue = computed(() => props.payments.some((row) => row.kind === 'deposit' && !row.paid_at && row.due_on < props.today));
const issues = computed(() =>
    [
        !active.value.length ? 'Нет действующей брони или резерва.' : null,
        active.value.some((row) => row.status === 'held') ? 'Есть позиции, ожидающие подтверждения.' : null,
        props.guestList && props.guestList.count < (props.booking.guests ?? 0) ? 'Список гостей не готов.' : null,
        overdue.value ? 'Срок оплаты аванса прошёл.' : null,
        props.handoff[0]?.action === 'hotel.handoff_returned' ? 'Служба размещения вернула бронь на уточнение.' : null,
    ].filter(Boolean),
);
</script>

<template>
    <Head title="Групповая бронь" />
    <AppLayout
        :breadcrumbs="[
            { title: 'Размещение', href: route('hospitality.index') },
            { title: 'Групповая бронь', href: route('hospitality.group', { group: booking.id }) },
        ]"
    >
        <main class="mx-auto grid w-full max-w-6xl gap-4 p-4 md:p-8">
            <header class="moon-header flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0 space-y-1">
                    <p class="text-sm text-muted-foreground">Групповая бронь №{{ booking.id }}</p>
                    <h1 class="break-words text-2xl font-semibold">{{ booking.title }}</h1>
                    <p v-if="booking.arrival_on && booking.departure_on" class="text-sm text-muted-foreground">
                        {{ russianDate(booking.arrival_on) }} - {{ russianDate(booking.departure_on) }} · {{ booking.guests ?? '—' }} гостей
                    </p>
                </div>
                <Link v-if="dealId" :href="route('deals.show', { deal: dealId })" class="rounded-lg border px-3 py-2 text-sm">Открыть сделку</Link>
            </header>
            <section v-if="issues.length" class="moon-panel space-y-2 border-amber-500/50 p-5">
                <h2 class="font-semibold">Требует внимания</h2>
                <ul class="list-disc space-y-1 pl-5 text-sm">
                    <li v-for="issue in issues" :key="issue ?? ''">{{ issue }}</li>
                </ul>
            </section>
            <div class="grid gap-4 md:grid-cols-2">
                <section class="moon-panel min-w-0 space-y-3 p-5">
                    <h2 class="font-semibold">Клиент и договорённости</h2>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                        <dt class="text-muted-foreground">Компания</dt>
                        <dd class="break-words">{{ booking.company?.name ?? '—' }}</dd>
                        <dt class="text-muted-foreground">Контакт</dt>
                        <dd class="break-words">{{ booking.contact?.name ?? '—' }}</dd>
                        <dt class="text-muted-foreground">Менеджер</dt>
                        <dd class="break-words">{{ booking.assignee?.name ?? 'Не назначен' }}</dd>
                        <dt class="text-muted-foreground">Размещение</dt>
                        <dd class="break-words">
                            {{ handoff[0] ? events[handoff[0].action] + (handoff[0].name ? ' · ' + handoff[0].name : '') : 'Передача не начата' }}
                        </dd>
                    </dl>
                    <p v-if="booking.notes" class="whitespace-pre-wrap break-words border-t pt-3 text-sm">{{ booking.notes }}</p>
                </section>
                <section class="moon-panel space-y-3 p-5">
                    <h2 class="font-semibold">Гости и оплата</h2>
                    <p v-if="guestList" class="text-sm">
                        <Link :href="route('hospitality.guests', { allocation: guestList.allocation })" class="underline"
                            >Распределено {{ guestList.count }} из {{ booking.guests }} гостей</Link
                        >
                    </p>
                    <p v-else class="text-sm text-muted-foreground">Список гостей доступен после подтверждения брони.</p>
                    <details v-if="archivedGuestLists.length" class="text-sm">
                        <summary class="cursor-pointer">Прежние списки гостей</summary>
                        <ul class="mt-2 space-y-2">
                            <li v-for="list in archivedGuestLists" :key="list.allocation">
                                <Link :href="route('hospitality.guests', { allocation: list.allocation })" class="underline">
                                    {{ russianDate(list.arrival_on) }} - {{ russianDate(list.departure_on) }}
                                </Link>
                            </li>
                        </ul>
                    </details>
                    <ul v-if="payments.length" class="divide-y border-t text-sm">
                        <li v-for="payment in payments" :key="payment.kind" class="flex flex-wrap justify-between gap-2 py-2">
                            <span>{{ payment.kind === 'deposit' ? 'Аванс' : 'Остаток' }} · {{ money.format(Number(payment.amount)) }}</span>
                            <span class="text-muted-foreground">{{
                                payment.paid_at ? 'Оплачено' : 'К оплате до ' + russianDate(payment.due_on)
                            }}</span>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-muted-foreground">График оплаты не задан.</p>
                </section>
            </div>
            <section class="moon-panel space-y-3 p-5">
                <h2 class="font-semibold">Номера и резервы</h2>
                <p v-if="!positions.length" class="text-sm text-muted-foreground">Позиций пока нет.</p>
                <ul class="divide-y">
                    <li v-for="row in positions" :key="row.id" class="flex flex-wrap justify-between gap-2 py-3 text-sm">
                        <div>
                            <strong>{{ row.property }} · {{ row.name }}</strong>
                            <p class="text-muted-foreground">
                                {{ russianDate(row.arrival_on) }} - {{ russianDate(row.departure_on) }} · {{ row.rooms }} ном.
                            </p>
                        </div>
                        <div>
                            {{
                                row.status === 'held' && row.expires_at && new Date(row.expires_at) <= new Date(generatedAt)
                                    ? 'Резерв истёк'
                                    : (status[row.status] ?? row.status)
                            }}
                            <p v-if="row.status === 'held' && row.expires_at" class="text-muted-foreground">
                                До {{ dateTime.format(new Date(row.expires_at)) }}
                            </p>
                            <a
                                v-if="dealId && row.confirmed_proposal_id"
                                :href="route('deals.proposal.pdf', { deal: dealId, proposal: row.confirmed_proposal_id })"
                                class="block underline"
                                >Согласованное КП</a
                            >
                        </div>
                    </li>
                </ul>
            </section>
        </main>
    </AppLayout>
</template>
