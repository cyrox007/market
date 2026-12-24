import { fireEvent, render } from '@testing-library/react';
import { renderToString } from 'react-dom/server';
import { describe, expect, it, vi } from 'vitest';
import SlideImage from './SlideImage';

describe('SlideImage', () => {
  it('publishes the critical responsive picture in SSR without a client effect', () => {
    const html = renderToString(
      <SlideImage image="/hero.jpg" imageMobile="/phone.jpg" mode="critical" />,
    );
    expect(html).toContain('<picture>');
    expect(html).toContain('media="(max-width: 549px)"');
    expect(html).toContain('srcSet="/phone.jpg"');
    expect(html).toContain('src="/hero.jpg"');
    expect(html).toContain('loading="eager"');
    expect(html).toContain('fetchPriority="high"');
  });

  it('keeps both network sources absent until the slide is requested', () => {
    const { container, rerender } = render(
      <SlideImage image="/hero.jpg" imageMobile="/phone.jpg" mode="inactive" />,
    );
    expect(container.querySelector('[src], [srcset]')).toBeNull();
    rerender(<SlideImage image="/hero.jpg" imageMobile="/phone.jpg" mode="preload" />);
    expect(container.querySelector('source')).toHaveAttribute('srcset', '/phone.jpg');
    expect(container.querySelector('img')).toHaveAttribute('src', '/hero.jpg');
    expect(container.querySelector('img')).toHaveAttribute('fetchpriority', 'low');
    rerender(<SlideImage image="/hero.jpg" imageMobile="/phone.jpg" mode="visible" />);
    expect(container.querySelector('img')).not.toHaveAttribute('fetchpriority');
  });

  it('does not request a missing image and uses the desktop source if mobile is absent', () => {
    const { container, rerender } = render(<SlideImage image="" mode="critical" />);
    expect(container.querySelector('picture')).toBeNull();
    rerender(<SlideImage image="/hero.jpg" mode="visible" />);
    expect(container.querySelector('source')).toBeNull();
    expect(container.querySelector('img')).toHaveAttribute('src', '/hero.jpg');
  });

  it('handles an error without keeping error or ready state after a source changes', () => {
    const onSettled = vi.fn();
    const { container, rerender } = render(
      <SlideImage image="/old.jpg" imageMobile="/phone.jpg" mode="visible" onSettled={onSettled} />,
    );
    const first = container.querySelector('img')!;
    fireEvent.error(first);
    expect(first.style.visibility).toBe('hidden');
    expect(onSettled.mock.calls).toEqual([[false]]);
    rerender(
      <SlideImage
        image="/old.jpg"
        imageMobile="/new-phone.jpg"
        mode="visible"
        onSettled={onSettled}
      />,
    );
    const next = container.querySelector('img')!;
    expect(next).not.toBe(first);
    expect(next.style.visibility).toBe('');
    expect(onSettled.mock.calls).toEqual([[false]]);
    fireEvent.load(next);
    expect(onSettled.mock.calls).toEqual([[false], [true]]);
  });
});
