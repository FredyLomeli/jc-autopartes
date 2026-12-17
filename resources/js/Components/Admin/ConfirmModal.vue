<script setup>
import { computed, onMounted, onUnmounted } from 'vue';
import { useConfirm } from '@/composables/useConfirm';

const { confirmState, resolveConfirm } = useConfirm();

const variantClasses = computed(() => {
    switch (confirmState.variant) {
        case 'success':
            return {
                iconBg: 'bg-emerald-100 text-emerald-700',
                button: 'bg-emerald-600 hover:bg-emerald-700 text-white',
            };
        case 'warning':
            return {
                iconBg: 'bg-amber-100 text-amber-700',
                button: 'bg-amber-600 hover:bg-amber-700 text-white',
            };
        case 'purple':
            return {
                iconBg: 'bg-purple-100 text-purple-700',
                button: 'bg-purple-700 hover:bg-purple-800 text-white',
            };
        case 'primary':
            return {
                iconBg: 'bg-dark/10 text-dark',
                button: 'bg-dark hover:bg-black text-white',
            };
        default:
            return {
                iconBg: 'bg-red-100 text-red-700',
                button: 'bg-primary hover:bg-primary-dark text-white',
            };
    }
});

const handleKeydown = (event) => {
    if (event.key === 'Escape' && confirmState.isOpen) {
        resolveConfirm(false);
    }
};

onMounted(() => window.addEventListener('keydown', handleKeydown));
onUnmounted(() => window.removeEventListener('keydown', handleKeydown));
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition ease-out duration-150"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition ease-in duration-100"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="confirmState.isOpen"
                class="fixed inset-0 z-[70] flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs"
                @click.self="resolveConfirm(false)"
            >
                <div
                    role="dialog"
                    aria-modal="true"
                    class="w-full max-w-md bg-white rounded-card border border-border shadow-2xl overflow-hidden"
                >
                    <div class="p-6 flex items-start gap-4">
                        <div
                            :class="variantClasses.iconBg"
                            class="w-11 h-11 rounded-full flex items-center justify-center shrink-0"
                        >
                            <svg v-if="confirmState.variant === 'success'" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                            </svg>
                            <svg v-else-if="confirmState.variant === 'purple'" class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6" />
                            </svg>
                            <svg v-else class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                        </div>

                        <div class="min-w-0 flex-1 space-y-1.5">
                            <h3 class="text-base font-extrabold text-dark leading-snug">
                                {{ confirmState.title }}
                            </h3>
                            <p class="text-xs sm:text-sm text-gray-600 leading-relaxed">
                                {{ confirmState.message }}
                            </p>
                        </div>
                    </div>

                    <div class="px-6 py-4 bg-surface border-t border-border flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                        <button
                            type="button"
                            @click="resolveConfirm(false)"
                            class="w-full sm:w-auto px-4 py-2 rounded-base border border-border bg-white hover:bg-gray-100 text-xs font-bold text-gray-700 transition-colors cursor-pointer"
                        >
                            {{ confirmState.cancelText }}
                        </button>
                        <button
                            type="button"
                            @click="resolveConfirm(true)"
                            :class="variantClasses.button"
                            class="w-full sm:w-auto px-5 py-2 rounded-base text-xs font-extrabold transition-colors shadow-xs cursor-pointer"
                        >
                            {{ confirmState.confirmText }}
                        </button>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
