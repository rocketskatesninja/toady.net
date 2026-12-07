<script setup>
import { Head } from '@inertiajs/vue3';
import { Inbox } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import NotificationsWidget from '@/Components/widgets/NotificationsWidget.vue';
</script>

<template>
    <Head title="Notifications" />
    <AppLayout>
        <template #title><span class="inline-flex items-center gap-1.5 font-mono text-accent glow tracking-wide"><Inbox :size="18" /> Notifications</span></template>

        <div class="max-w-2xl mx-auto bg-surface border border-line rounded-lg">
            <NotificationsWidget />
        </div>
    </AppLayout>
</template>
