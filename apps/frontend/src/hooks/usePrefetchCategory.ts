import { useCallback } from 'react';
import { setCategoryFragmentFromCategory } from '../lib/category-fragment-cache';
import type { Category } from '../lib/api';

/** Пока оптимизируется API, наведение заполняет только локальный фрагмент из уже загруженных данных. */
export function usePrefetchCategory() {
  return useCallback((category: Category) => setCategoryFragmentFromCategory(category), []);
}
