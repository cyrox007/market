import { useCallback } from 'react';

/**
 * Спекулятивные сетевые запросы при наведении временно отключены:
 * переход по ссылке сам загрузит раздел и список товаров через общий загрузчик.
 */
export function usePrefetchCategory() {
  return useCallback((_slug: string) => {}, []);
}
