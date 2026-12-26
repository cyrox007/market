import { act, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import OfflineBoundary from './OfflineBoundary';
import { PWA_NETWORK_UNAVAILABLE } from '../../lib/pwa-client';

describe('OfflineBoundary',()=>{
  afterEach(()=>{vi.restoreAllMocks();});
  it('removes already-loaded sensitive content and does not restore stale UI on online event',()=>{
    let connected=true;vi.spyOn(window.navigator,'onLine','get').mockImplementation(()=>connected);
    render(<OfflineBoundary enabled><div>synthetic private order and price</div></OfflineBoundary>);
    expect(screen.getByText('synthetic private order and price')).toBeInTheDocument();
    act(()=>{connected=false;window.dispatchEvent(new Event('offline'));});
    expect(screen.queryByText('synthetic private order and price')).not.toBeInTheDocument();
    expect(screen.getByRole('heading',{name:'Нет подключения к интернету'})).toBeInTheDocument();
    act(()=>{connected=true;window.dispatchEvent(new Event('online'));});
    expect(screen.getByRole('heading',{name:'Подключение восстановлено'})).toBeInTheDocument();
    expect(screen.queryByText('synthetic private order and price')).not.toBeInTheDocument();
  });
  it('blocks stale screen when the network transport fails despite browser online status',()=>{
    vi.spyOn(window.navigator,'onLine','get').mockReturnValue(true);
    render(<OfflineBoundary enabled><div>synthetic stale cart</div></OfflineBoundary>);
    act(()=>{window.dispatchEvent(new Event(PWA_NETWORK_UNAVAILABLE));});
    expect(screen.queryByText('synthetic stale cart')).not.toBeInTheDocument();
  });
  it('does not change ordinary disabled storefront behavior',()=>{
    vi.spyOn(window.navigator,'onLine','get').mockReturnValue(false);
    render(<OfflineBoundary enabled={false}><div>legacy content</div></OfflineBoundary>);
    expect(screen.getByText('legacy content')).toBeInTheDocument();
  });
});
