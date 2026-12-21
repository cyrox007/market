import { useCallback, useEffect, useRef, useState } from 'react';

export type SlideImageMode = 'critical' | 'visible' | 'preload' | 'inactive';

interface SlideImageProps {
  image?: string | null;
  imageMobile?: string | null;
  mode: SlideImageMode;
  onSettled?: (loaded: boolean) => void;
}

/** The browser selects the source; an inactive slide has no network-bearing markup. */
export default function SlideImage({ image, imageMobile, mode, onSettled }: SlideImageProps) {
  if (!image || mode === 'inactive') return null;

  return (
    <Picture
      key={JSON.stringify([image, imageMobile])}
      image={image}
      imageMobile={imageMobile}
      mode={mode}
      onSettled={onSettled}
    />
  );
}

function Picture({ image, imageMobile, mode, onSettled }: SlideImageProps) {
  const ref = useRef<HTMLImageElement>(null);
  const [failed, setFailed] = useState(false);
  const finish = useCallback(
    (loaded: boolean) => {
      setFailed(!loaded);
      onSettled?.(loaded);
    },
    [onSettled],
  );

  useEffect(() => {
    // The parser or cache can finish loading the image before hydration attaches events.
    const element = ref.current;
    if (element?.currentSrc && element.complete) finish(element.naturalWidth > 0);
  }, [finish]);

  return (
    <picture>
      {imageMobile ? <source media="(max-width: 549px)" srcSet={imageMobile} /> : null}
      <img
        ref={ref}
        src={image ?? undefined}
        alt=""
        loading="eager"
        fetchPriority={mode === 'critical' ? 'high' : mode === 'preload' ? 'low' : undefined}
        onLoad={() => finish(true)}
        onError={() => finish(false)}
        className="absolute inset-0 -z-10 size-full object-cover"
        style={failed ? { visibility: 'hidden' } : undefined}
      />
    </picture>
  );
}
