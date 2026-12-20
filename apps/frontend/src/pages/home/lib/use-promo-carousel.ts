import { useCallback, useEffect, useRef, useState } from 'react';
import type { Swiper as SwiperType } from 'swiper';
import type { SlideImageMode } from '../components/SlideImage';
import type { PromoItem } from '../components/PromoBoard/lib/promo-types';

export const PROMO_AUTOPLAY = { delay: 6000, disableOnInteraction: false, pauseOnMouseEnter: true };

function imageKey({ id, image, imageMobile }: PromoItem) {
  return JSON.stringify([id, image, imageMobile]);
}

interface CarouselOptions {
  critical?: boolean;
  canLoad?: boolean;
  canPreload?: boolean;
}

/** Both promo blocks use Swiper's logical index, not its loop-reordered DOM. */
export function usePromoCarousel(
  slides: PromoItem[],
  { critical = false, canLoad = true, canPreload = true }: CarouselOptions = {},
) {
  const swiperRef = useRef<SwiperType | null>(null);
  const progressRef = useRef<HTMLSpanElement>(null);
  const [controlsReady, setControlsReady] = useState(false);
  const [active, setActive] = useState(0);
  const [moving, setMoving] = useState(false);
  const [settled, setSettled] = useState<Record<string, boolean>>({});
  const activeIndex = active < slides.length ? active : 0;
  const current = slides[activeIndex];
  const nextIndex = (activeIndex + 1) % slides.length;
  const prepareNext =
    canPreload &&
    !moving &&
    slides.length > 1 &&
    current &&
    (!current.image || Object.hasOwn(settled, imageKey(current)));

  const recordImage = useCallback((key: string, loaded: boolean) => {
    setSettled((previous) =>
      previous[key] === loaded ? previous : { ...previous, [key]: loaded },
    );
  }, []);

  function imageProps(slide: PromoItem, index: number) {
    const key = imageKey(slide);
    let mode: SlideImageMode = 'inactive';
    if (critical && index === 0) mode = activeIndex === 0 ? 'critical' : 'visible';
    else if (canLoad && index === activeIndex) mode = 'visible';
    else if (Object.hasOwn(settled, key) || (prepareNext && index === nextIndex)) mode = 'preload';
    return { mode, onSettled: (loaded: boolean) => recordImage(key, loaded) };
  }

  return {
    active: activeIndex,
    swiperRef,
    controlsReady,
    onSwiper(instance: SwiperType) {
      swiperRef.current = instance;
      setControlsReady(true);
    },
    progressRef,
    imageProps,
    onSlideChange(instance: SwiperType) {
      setActive(instance.realIndex);
    },
    onSlideChangeTransitionStart() {
      setMoving(true);
    },
    onSlideChangeTransitionEnd() {
      setMoving(false);
    },
    onAutoplayTimeLeft(_instance: SwiperType, _timeLeft: number, progress: number) {
      if (progressRef.current) progressRef.current.style.width = `${(1 - progress) * 100}%`;
    },
  };
}

/** Attach only after hydration. The margin prepares the visible slide, not the carousel. */
export function usePromoViewport(enabled: boolean) {
  const ref = useRef<HTMLElement>(null);
  const [near, setNear] = useState(false);
  const [visible, setVisible] = useState(false);
  useEffect(() => {
    const node = ref.current;
    if (!enabled || !node) return;
    if (typeof IntersectionObserver === 'undefined') {
      // Keep the content usable in older browsers, without autoplaying an unseen carousel.
      setNear(true);
      return;
    }
    const proximity = new IntersectionObserver(([entry]) => setNear(entry.isIntersecting), {
      rootMargin: '240px 0px',
    });
    const viewport = new IntersectionObserver(([entry]) => setVisible(entry.isIntersecting));
    proximity.observe(node);
    viewport.observe(node);
    return () => {
      proximity.disconnect();
      viewport.disconnect();
    };
  }, [enabled]);
  return { ref, near, visible };
}
