import { reactive } from 'vue';

const state = reactive({
    isOpen: false,
    title: 'Confirmar acción',
    message: '',
    confirmText: 'Confirmar',
    cancelText: 'Cancelar',
    variant: 'danger',
});

let pendingResolver = null;

export function confirmDialog(options = {}) {
    if (pendingResolver) {
        pendingResolver(false);
        pendingResolver = null;
    }

    state.title = options.title || 'Confirmar acción';
    state.message = options.message || '¿Deseas continuar con esta acción?';
    state.confirmText = options.confirmText || 'Confirmar';
    state.cancelText = options.cancelText || 'Cancelar';
    state.variant = options.variant || 'danger';
    state.isOpen = true;

    return new Promise((resolve) => {
        pendingResolver = resolve;
    });
}

export function resolveConfirm(accepted) {
    state.isOpen = false;
    if (pendingResolver) {
        const resolve = pendingResolver;
        pendingResolver = null;
        resolve(Boolean(accepted));
    }
}

export function useConfirm() {
    return {
        confirmState: state,
        confirmDialog,
        resolveConfirm,
    };
}
