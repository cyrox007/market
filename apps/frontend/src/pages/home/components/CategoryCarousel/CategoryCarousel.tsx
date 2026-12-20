import type { CSSProperties } from 'react';
import { Swiper, SwiperSlide } from 'swiper/react';
import type { Swiper as SwiperInstance } from 'swiper/types';
import CategoryCard from './CategoryCard';
import type { CategoryCardItem } from './CategoryCard';
import { CarouselArrow, CarouselFade } from '../../../../components/ui/composites/Carousel';
import { useCarouselEdges } from '../../../../components/ui/composites/useCarouselEdges';
import { cn } from '../../../../lib/cn';
import { STOREFRONT_BLEED } from '../../../../lib/layout';

import 'swiper/css';

interface CategoryCarouselProps {
  items?: CategoryCardItem[];
  className?: string;
}

/** Дробное число карточек — намеренно: край следующей подсказывает, что список едет */
const PER_VIEW = { base: 7.14, md: 4.2, sm: 3.2 };
const GAP = 16;

/** Читаем фактическое CSS-смещение до первой раскладки и при изменении размера.
 * То же правило уже применяется к HTML до гидратации: состояние в React не требуется.
 */
function syncOffsets(swiper: SwiperInstance) {
  const offset = Number.parseFloat(
    getComputedStyle(swiper.el.parentElement!, '::before').width,
  ) || 0;
  swiper.params.slidesOffsetBefore = offset;
  swiper.params.slidesOffsetAfter = offset;
}

const geometry = {
  '--category-gap': `${GAP}px`,
  '--category-cards-small': PER_VIEW.sm,
  '--category-cards-medium': PER_VIEW.md,
  '--category-cards-large': PER_VIEW.base,
} as CSSProperties;

export default function CategoryCarousel({ items = [], className }: CategoryCarouselProps) {
  const { isBeginning, isEnd, swiperProps, prev, next } = useCarouselEdges();

  if (!items.length) return null;

  return (
    <section className={cn(STOREFRONT_BLEED, 'relative pt-[54px] max-md:pt-8', className)}>
      <div className="category-carousel-layout relative" style={geometry}>
        <Swiper
          className="category-carousel"
          spaceBetween={GAP}
          slidesPerView="auto"
          onBeforeInit={syncOffsets}
          onBeforeResize={syncOffsets}
          {...swiperProps}
        >
          {items.map((item) => (
            <SwiperSlide key={item.id}>
              <CategoryCard item={item} />
            </SwiperSlide>
          ))}
        </Swiper>

        <CarouselFade
          side="left"
          hidden={isBeginning}
          className="category-carousel-fade max-md:hidden"
        />
        <CarouselFade side="right" hidden={isEnd} className="category-carousel-fade category-carousel-fade-end max-md:hidden" />

        <CarouselArrow
          side="prev"
          hidden={isBeginning}
          label="Предыдущие категории"
          onClick={prev}
          // Центр по картинке, а не по карточке: под ней ещё зазор 8 и строка подписи 17
          className="top-[calc(50%-12.5px)] left-[calc(var(--category-offset)+14px)] max-md:left-4 max-vsm:left-2"
        />
        <CarouselArrow
          side="next"
          hidden={isEnd}
          label="Следующие категории"
          onClick={next}
          className="top-[calc(50%-12.5px)] right-[calc(var(--category-offset)+14px)] max-md:right-4 max-vsm:right-2"
        />
      </div>
    </section>
  );
}
