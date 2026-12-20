import { useSearchParams } from 'react-router-dom';
import { useSSR } from '../contexts/ssr-context';
import { useAuth } from './useAuth';

const normalizeOffer = (value: string | null | undefined) =>
  value && /^\d+$/.test(value) ? value : null;

/** Cache identity, not authentication: credentials never enter a listing key. */
export function useListingPricingContext() {
  const offer = normalizeOffer(useSearchParams()[0].get('offer'));
  const { user, isLoading: authPending, sessionRevision } = useAuth();
  const ssr = useSSR();
  const buyer = user?.id ?? null;
  const key = JSON.stringify([offer, buyer, sessionRevision]);
  const canUseSsr = !authPending && ssr?.authChecked === true &&
    sessionRevision === 0 && buyer === (ssr.user?.id ?? null) &&
    offer === normalizeOffer(ssr.privateOfferContext);
  return { key, offer, authPending, canUseSsr };
}
