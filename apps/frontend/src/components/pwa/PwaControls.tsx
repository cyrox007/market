import { useState, useSyncExternalStore } from 'react';
import { Download, RefreshCw } from 'lucide-react';
import Button from '../ui/primitives/Button';
import { getServerPwaSnapshot, pwaController } from '../../lib/pwa-client';

const usePwaState = () => useSyncExternalStore(pwaController.subscribe,pwaController.getSnapshot,getServerPwaSnapshot);

/** No prompt on load: installation is always a conscious button/browser action. */
export function PwaControls() {
  const state=usePwaState();
  const [checked, setChecked]=useState(false);
  if (!state.available) return null;
  return (
    <section aria-label="Приложение магазина" className="flex flex-col gap-3 text-ink-inverse">
      <h2 className="font-display text-18 font-semibold">Приложение магазина</h2>
      <div className="flex flex-wrap items-center gap-2">
        {!state.standalone && state.canInstall && <Button size="sm" leftIcon={<Download className="size-4" />} onClick={()=>void pwaController.install()}>Установить приложение</Button>}
        <Button size="sm" variant="secondary" leftIcon={<RefreshCw className="size-4" />} isLoading={state.checking}
          onClick={()=>{setChecked(false); void pwaController.checkUpdate().then(()=>setChecked(true));}}>Проверить обновления</Button>
      </div>
      {!state.standalone && !state.canInstall && <p className="text-14 leading-normal text-ink-inverse/80">
        {state.iosInstructions ? 'В Safari откройте «Поделиться» и выберите «На экран Домой».' : 'Если браузер поддерживает установку, она доступна в его меню.'}
      </p>}
      <p className="text-14 leading-normal text-ink-inverse/80" role="status">
        {state.failed?'Не удалось проверить обновления. Повторите при подключении к сети.':state.waiting?'Обновление готово. Закройте все открытые окна магазина и откройте приложение снова.':checked?'Проверка завершена. Новое обновление пока не ожидает применения.':state.standalone?'Приложение открыто в отдельном окне.':''}
      </p>
    </section>
  );
}

export function PwaUpdateNotice() {
  const state=usePwaState();
  if (!state.available || !state.waiting) return null;
  return <div role="status" className="bg-surface-grey px-4 py-3 text-center text-14 text-ink">Обновление магазина готово. Завершите текущую работу, закройте все окна магазина и откройте приложение снова.</div>;
}
