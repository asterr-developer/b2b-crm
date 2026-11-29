<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { russianDate } from '@/lib/russianFormat';
import { Head, Link, useForm } from '@inertiajs/vue3';

defineProps<{entries:{data:{id:number;rooms:number;notified_at:string|null;title:string;arrival_on:string;departure_on:string;category:string}[];prev_page_url:string|null;next_page_url:string|null}; requests:{id:number;title:string;arrival_on:string}[]; categories:{id:number;name:string;property:string}[]}>();
const add = useForm({group:'', category:'', rooms:1});
const change = useForm({action:''});
function update(id:number, action:string) {
    change.action = action;
    change.patch(route('hospitality.waitlist.change', {entry:id}), {preserveScroll:true});
}
</script>
<template>
    <Head title="Лист ожидания" />
    <AppLayout :breadcrumbs="[{title:'Размещение',href:'/hospitality'}, {title:'Лист ожидания',href:'/hospitality/waitlist'}]">
        <div class="moon-page space-y-4 p-4">
            <header class="moon-header"><h1 class="text-3xl font-semibold tracking-tight">Лист ожидания</h1><p class="text-muted-foreground">Когда освободятся номера на весь период, CRM создаст задачу по сделке.</p></header>
            <form class="moon-panel flex flex-wrap items-end gap-3 p-4" @submit.prevent="add.post(route('hospitality.waitlist.store'), {preserveScroll:true, onSuccess:()=>add.reset()})">
                <label>Заявка со сделкой <select v-model="add.group" required><option value="">Выберите заявку</option><option v-for="row in requests" :key="row.id" :value="row.id">{{ row.title }} · {{ russianDate(row.arrival_on) }}</option></select></label>
                <label>Категория <select v-model="add.category" required><option value="">Выберите категорию</option><option v-for="row in categories" :key="row.id" :value="row.id">{{ row.property }} · {{ row.name }}</option></select></label>
                <label>Номеров <input v-model="add.rooms" type="number" min="1" max="10000" required /></label>
                <button :disabled="add.processing">Добавить в ожидание</button>
                <p v-for="error in add.errors" :key="error" class="w-full" role="alert">{{ error }}</p>
            </form>
            <p v-for="error in change.errors" :key="error" role="alert">{{ error }}</p>
            <p v-if="!entries.data.length" class="moon-panel p-4">В листе ожидания пока нет заявок.</p>
            <article v-for="row in entries.data" :key="row.id" class="moon-panel flex flex-wrap items-center justify-between gap-3 p-4">
                <div><h2 class="font-semibold">{{ row.title }}</h2><p class="text-sm text-muted-foreground">{{ russianDate(row.arrival_on) }} - {{ russianDate(row.departure_on) }} · {{ row.category }} · номеров {{ row.rooms }}</p><p v-if="row.notified_at" class="text-sm">Задача менеджеру создана</p></div>
                <div class="flex flex-wrap gap-2"><button :disabled="change.processing" @click="update(row.id,'reserve')">Проверить и резервировать</button><button class="secondary" :disabled="change.processing" @click="update(row.id,'cancel')">Снять с ожидания</button></div>
            </article>
            <nav class="flex gap-4" aria-label="Страницы листа ожидания"><Link v-if="entries.prev_page_url" :href="entries.prev_page_url" class="moon-action">Назад</Link><Link v-if="entries.next_page_url" :href="entries.next_page_url" class="moon-action">Далее</Link></nav>
        </div>
    </AppLayout>
</template>
