import { useState } from 'react';
import { api } from '../lib/api';
import { runSessionTask } from '../lib/session-queue';
import { useCounters } from './useCounters';
import { useWishlistAndCompare } from './useWishlistAndCompare';

export function useProductCollection(kind: 'favorites' | 'compare') {
  const list = useWishlistAndCompare();
  const { refreshCompareCount, refreshWishlistCount } = useCounters();
  const [clearing, setClearing] = useState(false);
  const [clearError, setClearError] = useState('');
  async function clear() {
    if (clearing) return;
    setClearing(true);
    setClearError('');
    try {
      await runSessionTask(async () => {
        if (kind === 'compare') {
          await api.compare.clear();
          return;
        }
        for (const id of list.wishlistProductIds) {
          try {
            await api.wishlist.remove(id);
          } catch (error) {
            if ((error as { status?: number }).status !== 404) throw error;
          }
        }
      });
    } catch {
      setClearError('Не удалось удалить все товары. Попробуйте ещё раз.');
    } finally {
      try {
        if (kind === 'compare') await Promise.all([list.mutateCompare(), refreshCompareCount()]);
        else await Promise.all([list.mutateWishlist(), refreshWishlistCount()]);
      } finally {
        setClearing(false);
      }
    }
  }
  return { ...list, clearing, clearError, clear };
}
