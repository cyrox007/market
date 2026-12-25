import { useEffect, useLayoutEffect, useRef } from 'react';
import type { ReactNode, RefObject } from 'react';
import { focusableIn } from './focusable';
import { cn } from '../../../lib/cn';
import PresencePortal from './PresencePortal';
import { transitionMs, useCloseUnlessLeaving } from './usePresence';

interface PopoverProps {
  open: boolean;
  /** Клик мимо или Esc. Состояние open меняет вызывающий */
  onClose: () => void;
  /** Кнопка, под которой стоит окно. Нажатие на неё окно не закрывает — она переключает сама */
  anchorRef: RefObject<HTMLElement | null>;
  /** Название окна для читалки */
  label: string;
  /** Нужен, чтобы связать кнопку с окном через aria-controls */
  id?: string;
  /** Низ окна — например, кнопка «Показать N товаров» */
  footer?: ReactNode;
  className?: string;
  contentClassName?: string;
  align?: 'start' | 'end';
  /** При нехватке места снизу открыть над кнопкой. */
  flip?: boolean;
  children: ReactNode;
}

/** Зазор от кнопки и минимальный отступ от краёв экрана, px */
const GAP = 8;
const EDGE = 16;

const MOTION = { enterMs: 150, leaveMs: 100 };

/** Окно под кнопкой; в body, чтобы его не обрезал прокручиваемый ряд кнопок (market-docs/45) */
export default function Popover(props: PopoverProps) {
  return (
    <PresencePortal open={props.open} motion={MOTION}>
      {({ shown, leaving }) => <PopoverPanel {...props} shown={shown} leaving={leaving} />}
    </PresencePortal>
  );
}

interface PopoverPanelProps extends PopoverProps {
  shown: boolean;
  leaving: boolean;
}

function PopoverPanel({
  shown,
  leaving,
  onClose,
  anchorRef,
  label,
  id,
  footer,
  className,
  contentClassName,
  align = 'start',
  children,
  flip = false,
}: PopoverPanelProps) {
  const panelRef = useRef<HTMLDivElement>(null);
  const close = useCloseUnlessLeaving(onClose, leaving);

  useLayoutEffect(() => {
    const place = () => {
      const anchor = anchorRef.current;
      const panel = panelRef.current;
      if (!anchor || !panel) return;
      const a = anchor.getBoundingClientRect();
      const width = panel.getBoundingClientRect().width;
      const rightmost = window.innerWidth - EDGE - width;
      const height = panel.getBoundingClientRect().height;
      const top =
        flip && a.bottom + GAP + height > window.innerHeight - EDGE
          ? Math.max(EDGE, a.top - GAP - height)
          : a.bottom + GAP;
      panel.style.top = `${top}px`;
      const left = align === 'end' ? a.right - width : a.left;
      panel.style.left = `${Math.max(EDGE, Math.min(left, rightmost))}px`;
    };
    place();
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(place);
    if (panelRef.current) observer?.observe(panelRef.current);
    window.addEventListener('resize', place);
    // capture: прокрутка любого контейнера, в том числе ряда кнопок, сдвигает триггер
    window.addEventListener('scroll', place, true);
    return () => {
      observer?.disconnect();
      window.removeEventListener('resize', place);
      window.removeEventListener('scroll', place, true);
    };
  }, [align, anchorRef, flip, className]);

  useEffect(() => {
    const panel = panelRef.current;
    if (!panel) return;
    (focusableIn(panel)[0] ?? panel).focus({ preventScroll: true });

    const handleKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape' && close.current()) anchorRef.current?.focus();
    };
    const handlePointerDown = (event: PointerEvent) => {
      const target = event.target as Node | null;
      if (!target || panel.contains(target) || anchorRef.current?.contains(target)) return;
      close.current();
    };

    document.addEventListener('keydown', handleKey);
    document.addEventListener('pointerdown', handlePointerDown);
    return () => {
      document.removeEventListener('keydown', handleKey);
      document.removeEventListener('pointerdown', handlePointerDown);
    };
  }, [anchorRef, close]);

  return (
    <div
      ref={panelRef}
      id={id}
      role="dialog"
      aria-label={label}
      tabIndex={-1}
      className={cn(
        'fixed z-50 flex max-h-[calc(100vh-32px)] max-w-[calc(100vw-32px)] flex-col',
        'rounded-popover bg-surface shadow-popover outline-none',
        'transition-[opacity,transform] motion-reduce:transition-none',
        leaving ? 'pointer-events-none ease-in' : 'ease-out',
        shown ? 'translate-y-0 opacity-100' : '-translate-y-1 opacity-0',
        className,
      )}
      style={transitionMs(MOTION, leaving)}
    >
      <div
        className={cn(
          'scroll-thin min-h-0 flex-1 overflow-y-auto p-5',
          footer ? 'pb-4' : undefined,
          contentClassName,
        )}
      >
        {children}
      </div>
      {footer && <div className="shrink-0 px-5 pb-5">{footer}</div>}
    </div>
  );
}
