import { SmartLink } from '../../../../../components/ui/primitives';
import { SliderArrowIcon } from '../../../../../components/ui/icons/slider-arrow';
import { Swiper, SwiperSlide } from 'swiper/react';
import { Autoplay } from 'swiper/modules';
import { Badge } from '../../../../../components/ui/primitives';
import { cn } from '../../../../../lib/cn';
import type { PromoItem } from '../lib/promo-types';
import SlideImage from '../../SlideImage';
import { PROMO_AUTOPLAY, usePromoCarousel } from '../../../lib/use-promo-carousel';

import 'swiper/css';

interface PromoSliderProps {
  slides: PromoItem[];
  className?: string;
}

const ARROW =
  'absolute top-1/2 z-10 h-[37px] w-[17px] -translate-y-1/2 text-ink-inverse outline-none transition-opacity hover:opacity-70 focus-visible:opacity-70 max-vsm:hidden';

/** Большая карточка блока: карусель промо. Замеры из Figma — market-docs/17-promo-board.md */
export default function PromoSlider({ slides, className }: PromoSliderProps) {
  const carousel = usePromoCarousel(slides, { critical: true });
  const { active, swiperRef, progressRef } = carousel;

  if (!slides.length) return null;

  return (
    <div className={cn('relative isolate overflow-hidden rounded-card bg-surface-grey', className)}>
      <Swiper
        modules={[Autoplay]}
        onSwiper={carousel.onSwiper}
        loop={slides.length > 1}
        autoplay={slides.length > 1 ? PROMO_AUTOPLAY : false}
        onSlideChange={carousel.onSlideChange}
        onSlideChangeTransitionStart={carousel.onSlideChangeTransitionStart}
        onSlideChangeTransitionEnd={carousel.onSlideChangeTransitionEnd}
        onAutoplayTimeLeft={carousel.onAutoplayTimeLeft}
        className="size-full"
      >
        {slides.map((slide, index) => (
          <SwiperSlide key={slide.id}>
            <PromoSlide slide={slide} imageProps={carousel.imageProps(slide, index)} />
          </SwiperSlide>
        ))}
      </Swiper>

      {slides.length > 1 ? (
        <>
          <button
            type="button"
            disabled={!carousel.controlsReady}
            aria-label="Предыдущий слайд"
            onClick={() => swiperRef.current?.slidePrev()}
            className={cn(ARROW, 'left-[42px]')}
          >
            <SliderArrowIcon className="size-full" />
          </button>
          <button
            type="button"
            disabled={!carousel.controlsReady}
            aria-label="Следующий слайд"
            onClick={() => swiperRef.current?.slideNext()}
            className={cn(ARROW, 'right-[42px]')}
          >
            <SliderArrowIcon className="size-full -scale-x-100" />
          </button>

          <div className="absolute inset-x-0 bottom-[42px] z-10 flex items-center justify-center gap-2 max-md:bottom-6">
            {slides.map((slide, index) => {
              const isActive = index === active;
              return (
                <button
                  key={slide.id}
                  type="button"
                  disabled={!carousel.controlsReady}
                  aria-label={`Слайд ${index + 1}`}
                  aria-current={isActive}
                  onClick={() => swiperRef.current?.slideToLoop(index)}
                  className={cn(
                    'h-1.5 overflow-hidden rounded-[3px] outline-none transition-[width] duration-slow',
                    isActive
                      ? 'w-[22px] bg-ink-inverse/50'
                      : 'w-1.5 bg-ink-inverse/50 hover:opacity-80',
                  )}
                >
                  {isActive ? (
                    <span
                      ref={progressRef}
                      style={{ width: '0%' }}
                      className="block h-full rounded-[3px] bg-brand-yellow"
                    />
                  ) : null}
                </button>
              );
            })}
          </div>
        </>
      ) : null}
    </div>
  );
}

function PromoSlide({
  slide,
  imageProps,
}: {
  slide: PromoItem;
  imageProps: Pick<React.ComponentProps<typeof SlideImage>, 'mode' | 'onSettled'>;
}) {
  const { title, description, badge, image, imageMobile, to } = slide;

  const content = (
    <>
      <SlideImage image={image} imageMobile={imageMobile} {...imageProps} />

      {/* Тень из макета: чёрный 60% слева, к правому краю сходит на нет */}
      <div className="absolute inset-0 -z-10 bg-gradient-to-r from-black/60 to-transparent" />

      {/* Место под бейдж занято всегда, иначе на слайде без него заголовок уезжает вверх */}
      <Badge
        variant="sale"
        size="md"
        className={cn('uppercase tracking-[0.48px]', !badge && 'invisible')}
      >
        {badge || ' '}
      </Badge>

      <div className="storefront-promo-text flex max-w-[458px] flex-col gap-3 text-ink-inverse">
        <h2 className="font-display text-52 font-bold leading-none max-xl:text-44 max-vsm:text-32">
          {title}
        </h2>
        {/* Две строки резервируются в em: высота едет за кеглем и не требует чисел по брейкпойнтам */}
        <p className="min-h-[2.5em] whitespace-pre-line text-18 font-medium leading-tight max-vsm:text-13">
          {description}
        </p>
      </div>
    </>
  );

  // Слева 80: стрелка занимает 42…59, между ней и текстом остаётся воздух
  const shell =
    'storefront-promo-copy relative isolate flex size-full flex-col items-start justify-center gap-12 px-5 py-[42px] pl-20 max-md:gap-6 max-md:py-6 max-vsm:px-4 max-vsm:pl-4';

  return to ? (
    <SmartLink to={to} className={cn(shell, 'outline-none')}>
      {content}
    </SmartLink>
  ) : (
    <div className={shell}>{content}</div>
  );
}
