import { createContext, useContext, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import Button from '../ui/primitives/Button';
import { supportTopicUrl, type ServiceTopic } from './service-topics';

export const SupportLauncherContext = createContext<((topic?: ServiceTopic) => void) | null>(null);

export function SupportLauncher({ children, className }: { children: ReactNode; className?: string }) {
  const open = useContext(SupportLauncherContext);
  return open ? <button type="button" aria-haspopup="dialog" aria-label="Написать менеджеру" title="Написать менеджеру" className={className} onClick={() => open()}>{children}</button>
    : <Link to="/support" aria-label="Написать менеджеру" title="Написать менеджеру" className={className}>{children}</Link>;
}

/** Service actions share the ordinary storefront chat; a direct route remains a
 * useful fallback when the shared layout is unavailable. */
export function SupportTopicAction({ topic, children, className, inline = false, label }: {
  topic: ServiceTopic; children: ReactNode; className?: string; inline?: boolean; label?: string;
}) {
  const open = useContext(SupportLauncherContext);
  if (inline) return open
    ? <button type="button" className={className} aria-label={label} aria-haspopup="dialog" onClick={() => open(topic)}>{children}</button>
    : <Link to={supportTopicUrl(topic)} className={className} aria-label={label}>{children}</Link>;
  return open
    ? <Button type="button" size="sm" className={className} aria-label={label} aria-haspopup="dialog" onClick={() => open(topic)}>{children}</Button>
    : <Button to={supportTopicUrl(topic)} size="sm" className={className} aria-label={label}>{children}</Button>;
}
