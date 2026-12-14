/// <reference types="vite/client" />
import { createInertiaApp, router } from '@inertiajs/react';
import { ReactNode, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import ErrorBoundary from './Components/ErrorBoundary';
import { PetarungPreloader } from './Components/PetarungPreloader';

const MIN_PRELOADER_MS = 1800;
const SAFETY_TIMEOUT_MS = 12000;

function emitMenuLoading(loading: boolean) {
  window.dispatchEvent(new CustomEvent('app:menu-loading', { detail: { loading } }));
}

function PetarungNavigationShell({ children }: { children: ReactNode }) {
  const [preloaderVisible, setPreloaderVisible] = useState(false);
  const startedAtRef = useRef(0);
  const isLoginFlowRef = useRef(false);
  const hideTimerRef = useRef<number | null>(null);
  const safetyTimerRef = useRef<number | null>(null);

  useEffect(() => {
    const clearTimers = () => {
      if (hideTimerRef.current !== null) {
        window.clearTimeout(hideTimerRef.current);
        hideTimerRef.current = null;
      }
      if (safetyTimerRef.current !== null) {
        window.clearTimeout(safetyTimerRef.current);
        safetyTimerRef.current = null;
      }
    };

    const hideNow = () => {
      clearTimers();
      isLoginFlowRef.current = false;
      setPreloaderVisible(false);
      emitMenuLoading(false);
    };

    const removeStart = router.on('start', (event) => {
      const visit = event.detail.visit;
      const method = String(visit.method || 'get').toLowerCase();
      const targetPath = visit.url?.pathname ?? '';
      const isLoginSubmit = method === 'post' && targetPath === '/login';
      const isMenuNav =
        method === 'get' &&
        (!visit.only || visit.only.length === 0) &&
        !visit.preserveState;

      if (!isLoginSubmit && !isMenuNav) return;

      clearTimers();
      startedAtRef.current = Date.now();
      isLoginFlowRef.current = isLoginSubmit;
      setPreloaderVisible(true);
      if (isMenuNav) {
        emitMenuLoading(true);
      }

      safetyTimerRef.current = window.setTimeout(hideNow, SAFETY_TIMEOUT_MS);
    });

    const removeFinish = router.on('finish', () => {
      if (!startedAtRef.current) return;

      if (isLoginFlowRef.current && window.location.pathname === '/login') {
        hideNow();
        return;
      }

      const elapsed = Date.now() - startedAtRef.current;
      const remaining = Math.max(0, MIN_PRELOADER_MS - elapsed);

      clearTimers();
      if (remaining === 0) {
        hideNow();
      } else {
        hideTimerRef.current = window.setTimeout(hideNow, remaining);
      }
    });

    const removeError = router.on('error', () => {
      if (isLoginFlowRef.current && window.location.pathname === '/login') {
        hideNow();
      }
    });

    return () => {
      clearTimers();
      removeStart();
      removeFinish();
      removeError();
    };
  }, []);

  return (
    <>
      {children}
      <PetarungPreloader visible={preloaderVisible} />
    </>
  );
}

const pages = import.meta.glob<{ default: any }>('./Pages/**/*.tsx');

createInertiaApp({
  resolve: async (name) => {
    const loader = pages[`./Pages/${name}.tsx`];
    if (!loader) {
      throw new Error(`Halaman Inertia tidak ditemukan: ./Pages/${name}.tsx`);
    }
    const pageModule = await loader();
    return pageModule.default;
  },
  setup({ el, App, props }) {
    createRoot(el).render(
      <ErrorBoundary>
        <PetarungNavigationShell>
          <App {...props} />
        </PetarungNavigationShell>
      </ErrorBoundary>
    );
  },
});
