<script setup lang="ts">
import { russianDate } from '@/lib/russianFormat';
import { Head, useForm } from '@inertiajs/vue3';

defineProps<{
    proposal: {
        version: number;
        title: string;
        company: string;
        total: number;
        discount: number;
        items: { name: string; quantity: number | string; price_minor: number }[];
        bookingChange: { arrival_on: string; departure_on: string; guests: number } | null;
        rooms: { name: string; rooms: number }[];
    };
    decision: string | null;
    canRespond: boolean;
}>();
const form = useForm({ decision: '', comment: '' });
const money = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB' });
function respond() {
    form.post(window.location.href, { preserveScroll: true });
}
</script>

<template>
    <Head title="Коммерческое предложение" />
    <main class="mx-auto grid max-w-3xl gap-4 p-4 md:p-8">
        <header class="moon-header space-y-1">
            <p class="text-sm text-muted-foreground">Коммерческое предложение №{{ proposal.version }} · {{ proposal.company }}</p>
            <h1 class="break-words text-2xl font-semibold">{{ proposal.title }}</h1>
        </header>
        <section class="moon-panel space-y-3 p-5">
            <h2 class="font-semibold">Состав предложения</h2>
            <div v-if="proposal.bookingChange" class="text-sm">
                <p>
                    {{ russianDate(proposal.bookingChange.arrival_on) }} - {{ russianDate(proposal.bookingChange.departure_on) }} · гостей
                    {{ proposal.bookingChange.guests }}
                </p>
                <p v-for="room in proposal.rooms" :key="room.name">{{ room.name }} · {{ room.rooms }} ном.</p>
            </div>
            <ul class="divide-y border-y">
                <li v-for="(item, index) in proposal.items" :key="index" class="flex flex-wrap justify-between gap-2 py-2 text-sm">
                    <span class="min-w-0 break-words">{{ item.name }}</span
                    ><span class="tabular-nums">{{ item.quantity }} × {{ money.format(item.price_minor / 100) }}</span>
                </li>
            </ul>
            <p v-if="proposal.discount" class="text-sm text-muted-foreground">Скидка {{ proposal.discount }}%</p>
            <p class="font-semibold">Итого {{ money.format(proposal.total / 100) }}</p>
        </section>
        <form v-if="canRespond" class="moon-panel space-y-4 p-5" @submit.prevent="respond">
            <fieldset class="space-y-3">
                <legend class="mb-2 font-semibold">Ваш ответ</legend>
                <label class="flex items-center gap-2 text-sm"
                    ><input v-model="form.decision" type="radio" name="decision" value="accepted" required /> Принять предложение</label
                >
                <label class="flex items-center gap-2 text-sm"
                    ><input v-model="form.decision" type="radio" name="decision" value="changes_requested" required /> Запросить правки</label
                >
            </fieldset>
            <label class="grid gap-1 text-sm"
                >Комментарий<span class="sr-only">{{ form.decision === 'changes_requested' ? ' (обязательный)' : '' }}</span>
                <textarea
                    v-model="form.comment"
                    rows="3"
                    maxlength="2000"
                    :required="form.decision === 'changes_requested'"
                    class="rounded-lg border bg-background p-2"
                />
            </label>
            <p v-if="form.errors.comment || form.errors.decision" class="text-sm text-destructive" role="alert">
                {{ form.errors.comment || form.errors.decision }}
            </p>
            <button
                class="rounded-lg bg-primary px-4 py-2 text-sm text-primary-foreground disabled:opacity-60"
                :disabled="form.processing || !form.decision"
            >
                Отправить ответ
            </button>
        </form>
        <p v-else class="moon-panel p-5 text-sm" role="status">
            {{
                decision === 'accepted'
                    ? 'Предложение принято. Менеджер получил ваш ответ.'
                    : decision === 'changes_requested'
                      ? 'Запрос на правки отправлен менеджеру.'
                      : 'Ответ по этой версии недоступен.'
            }}
        </p>
    </main>
</template>
