<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { russianDate } from '@/lib/russianFormat';
import { Head, Link, useForm } from '@inertiajs/vue3';

defineProps<{rates:{data:{id:number;company:string;category:string;property:string;starts_on:string;ends_on:string;price:string|number}[];prev_page_url:string|null;next_page_url:string|null}; companies:{id:number;name:string}[]; categories:{id:number;name:string;property:string}[]}>();
const rate = useForm({company_id:'',hotel_room_type_id:'',starts_on:'',ends_on:'',price:''});
const rubles = new Intl.NumberFormat('ru-RU',{style:'currency',currency:'RUB'});
</script>
<template>
    <Head title="Корпоративные тарифы" />
    <AppLayout :breadcrumbs="[{title:'Размещение',href:'/hospitality'}, {title:'Корпоративные тарифы',href:'/hospitality/rates'}]">
        <div class="moon-page space-y-4 p-4">
            <header class="moon-header"><h1 class="text-3xl font-semibold tracking-tight">Корпоративные тарифы</h1><p class="text-muted-foreground">Цена за ночь по договору с компанией. Повторное сохранение того же периода обновляет цену для новых предложений.</p></header>
            <form class="moon-panel grid items-end gap-3 p-4 sm:grid-cols-2 lg:grid-cols-3" @submit.prevent="rate.post(route('hospitality.rates.store'),{preserveScroll:true,onSuccess:()=>rate.reset()})">
                <label>Компания <select v-model="rate.company_id" required><option value="">Выберите компанию</option><option v-for="row in companies" :key="row.id" :value="row.id">{{ row.name }}</option></select></label>
                <label>Категория <select v-model="rate.hotel_room_type_id" required><option value="">Выберите категорию</option><option v-for="row in categories" :key="row.id" :value="row.id">{{ row.property }} · {{ row.name }}</option></select></label>
                <label>Начало периода <input v-model="rate.starts_on" type="date" required /></label>
                <label>Последняя ночь <input v-model="rate.ends_on" type="date" required /></label>
                <label>Цена за ночь, ₽ <input v-model="rate.price" type="number" step=".01" min=".01" required /></label>
                <button :disabled="rate.processing">Сохранить тариф</button>
                <p v-for="error in rate.errors" :key="error" role="alert">{{ error }}</p>
            </form>
            <p v-if="!rates.data.length" class="moon-panel p-4">Корпоративных тарифов пока нет.</p>
            <article v-for="row in rates.data" :key="row.id" class="moon-panel flex flex-wrap justify-between gap-3 p-4">
                <div><h2 class="font-semibold">{{ row.company }} · {{ row.property }} · {{ row.category }}</h2><p class="text-sm text-muted-foreground">{{ russianDate(row.starts_on) }} - {{ russianDate(row.ends_on) }}</p></div>
                <strong>{{ rubles.format(Number(row.price)) }} за ночь</strong>
            </article>
            <nav class="flex gap-4" aria-label="Страницы тарифов"><Link v-if="rates.prev_page_url" :href="rates.prev_page_url" class="moon-action">Назад</Link><Link v-if="rates.next_page_url" :href="rates.next_page_url" class="moon-action">Далее</Link></nav>
        </div>
    </AppLayout>
</template>
