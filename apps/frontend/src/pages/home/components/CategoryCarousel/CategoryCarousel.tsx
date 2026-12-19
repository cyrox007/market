import type { CSSProperties } from 'react';
import { Swiper, SwiperSlide } from 'swiper/react';
import CategoryCard from './CategoryCard';
import type { CategoryCardItem } from './CategoryCard';
import { CarouselArrow, CarouselFade } from '../../../../components/ui/composites/Carousel';
import { useCarouselEdges } from '../../../../components/ui/composites/useCarouselEdges';
import { cn } from '../../../../lib/cn';

import 'swiper/css';

interface CategoryCarouselProps {
  items?: CategoryCardItem[];
  className?: string;
}

/** Дробное число карточек — намеренно: край следующей подсказывает, что список едет */
const PER_VIEW = { base: 7.14, md: 4.2, sm: 3.2 };
const GAP = 16;

/** Карусель идёт от края до края: боковых отступов страницы у неё нет */
const FULL_WIDTH = 'mx-auto w-full max-w-[1440px]';

/**
 * Отступы по краям прокрутки. В крайних положениях карточка встаёт вровень с колонкой
 * страницы — те же 100, что у остальных блоков. В середине прокрутки карточки уходят
 * под оба края.
 * Swiper применяет только один брейкпойнт, наибольший подходящий, и незаданное в нём
 * берёт из базовых значений, а не у соседа снизу. Поэтому оба смещения указаны в каждом.
 */
const EDGE = {
  vsm: { before: 16, after: 16 },
  sm: { before: 24, after: 24 },
  md: { before: 24, after: 24 },
  base: { before: 100, after: 100 },
};

const geometry = {
  '--category-gap': `${GAP}px`,
  '--category-offset-mobile': `${EDGE.vsm.before}px`,
  '--category-offset-tablet': `${EDGE.sm.before}px`,
  '--category-offset-desktop': `${EDGE.base.before}px`,
  '--category-cards-small': PER_VIEW.sm,
  '--category-cards-medium': PER_VIEW.md,
  '--category-cards-large': PER_VIEW.base,
} as CSSProperties;

export default function CategoryCarousel({ items = [], className }: CategoryCarouselProps) {
  const { isBeginning, isEnd, swiperProps, prev, next } = useCarouselEdges();

  if (!items.length) return null;

  return (
    <section className={cn(FULL_WIDTH, 'relative pt-[54px] max-md:pt-8', className)}>
      <div className="category-carousel-layout relative" style={geometry}>
        <Swiper
          className="category-carousel"
          spaceBetween={GAP}
          slidesPerView="auto"
          slidesOffsetBefore={EDGE.vsm.before}
          slidesOffsetAfter={EDGE.vsm.after}
          breakpoints={{
            550: {
              slidesOffsetBefore: EDGE.sm.before,
              slidesOffsetAfter: EDGE.sm.after,
            },
            769: {
              slidesOffsetBefore: EDGE.md.before,
              slidesOffsetAfter: EDGE.md.after,
            },
            980: {
              slidesOffsetBefore: EDGE.base.before,
              slidesOffsetAfter: EDGE.base.after,
            },
          }}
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
          className="top-[calc(50%-12.5px)] left-[114px] max-md:left-4 max-vsm:left-2"
        />
        <CarouselArrow
          side="next"
          hidden={isEnd}
          label="Следующие категории"
          onClick={next}
          className="top-[calc(50%-12.5px)] right-[114px] max-md:right-4 max-vsm:right-2"
        />
      </div>
    </section>
  );
}
