<script setup>
import { ref, watch } from 'vue';

const props = defineProps({
    user: {
        type: Object,
        required: true,
    },
    size: {
        type: String,
        default: 'md',
    },
});

const imageFailed = ref(false);

watch(() => props.user.avatar, () => {
    imageFailed.value = false;
});

const sizes = {
    md: 'w-12 h-12 text-lg',
    lg: 'w-16 h-16 text-xl',
    xl: 'w-24 h-24 text-3xl',
};
</script>

<template>
    <img
        v-if="user.avatar && !imageFailed"
        :src="user.avatar"
        :alt="`Photo de profil de ${user.name}`"
        :class="[sizes[size], 'shrink-0 rounded-full object-cover']"
        @error="imageFailed = true"
    >
    <div
        v-else
        :class="[sizes[size], 'shrink-0 rounded-full bg-gradient-to-br from-purple-500 to-blue-600 flex items-center justify-center text-white font-bold']"
        aria-hidden="true"
    >
        {{ user.name?.charAt(0).toUpperCase() || '?' }}
    </div>
</template>
