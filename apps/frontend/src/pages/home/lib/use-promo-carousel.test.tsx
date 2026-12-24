import { act, renderHook } from '@testing-library/react';
import type { Swiper } from 'swiper';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { PromoItem } from '../components/PromoBoard/lib/promo-types';
import { usePromoCarousel, usePromoViewport } from './use-promo-carousel';

const slides = Array.from({ length: 10 }, (_, id): PromoItem => ({
  id,
  title: `Слайд ${id}`,
  image: `/${id}.jpg`,
}));
const instance = (realIndex: number) => ({ realIndex, activeIndex: 99 }) as Swiper;

describe('usePromoCarousel', () => {
  it('requests only one successor after the active source settles, using realIndex', () => {
    const { result } = renderHook(() => usePromoCarousel(slides, { critical: true }));
    const modes = () => slides.map(result.current.imageProps).map((p) => p.mode);
    expect(modes()).toEqual(['critical', ...Array(9).fill('inactive')]);
    act(() => result.current.imageProps(slides[0], 0).onSettled(true));
    expect(modes()).toEqual(['critical', 'preload', ...Array(8).fill('inactive')]);
    act(() => result.current.onSlideChange(instance(9)));
    expect(modes()[9]).toBe('visible');
    expect(modes()[1]).toBe('inactive');
    act(() => result.current.imageProps(slides[9], 9).onSettled(false));
    act(() => result.current.onSlideChangeTransitionEnd());
    act(() => result.current.onSlideChange(instance(0)));
    act(() => result.current.onSlideChangeTransitionEnd());
    expect(modes()[0]).toBe('critical');
    expect(modes()[1]).toBe('preload');
  });

  it('does not transfer readiness to a replacement URL for the same ID', () => {
    const { result, rerender } = renderHook(
      (items: PromoItem[]) => usePromoCarousel(items, { critical: true }),
      { initialProps: slides },
    );
    act(() => result.current.imageProps(slides[0], 0).onSettled(true));
    expect(result.current.imageProps(slides[1], 1).mode).toBe('preload');
    rerender([{ ...slides[0], imageMobile: '/replacement.jpg' }, ...slides.slice(1)]);
    expect(result.current.imageProps(slides[1], 1).mode).toBe('inactive');
  });

  it('does not start lower images offscreen, or preload until visible', () => {
    const { result, rerender } = renderHook(
      (options: { canLoad: boolean; canPreload: boolean }) => usePromoCarousel(slides, options),
      { initialProps: { canLoad: false, canPreload: false } },
    );
    const mode = (i: number) => result.current.imageProps(slides[i], i).mode;
    expect(mode(0)).toBe('inactive');
    rerender({ canLoad: true, canPreload: false });
    expect(mode(0)).toBe('visible');
    act(() => result.current.imageProps(slides[0], 0).onSettled(true));
    expect(mode(1)).toBe('inactive');
    rerender({ canLoad: true, canPreload: true });
    expect(mode(1)).toBe('preload');
  });
});

describe('usePromoViewport', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('disconnects both observers on unmount', () => {
    const disconnect = vi.fn();
    const observe = vi.fn();
    vi.stubGlobal(
      'IntersectionObserver',
      class {
        observe = observe;
        disconnect = disconnect;
      },
    );
    const { result, rerender, unmount } = renderHook(
      (enabled: boolean) => usePromoViewport(enabled),
      { initialProps: false },
    );
    result.current.ref.current = document.createElement('section');
    rerender(true);
    expect(observe).toHaveBeenCalledTimes(2);
    unmount();
    expect(disconnect).toHaveBeenCalledTimes(2);
  });
});
