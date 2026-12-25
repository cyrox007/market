import { createContext, useContext, type ReactNode } from 'react';
import { Link } from 'react-router-dom';

export const SupportLauncherContext = createContext<(() => void) | null>(null);

export function SupportLauncher({ children, className }: { children: ReactNode; className?: string }) {
  const open = useContext(SupportLauncherContext);
  return open ? <button type="button" aria-haspopup="dialog" aria-label="Написать менеджеру" title="Написать менеджеру" className={className} onClick={open}>{children}</button>
    : <Link to="/support" aria-label="Написать менеджеру" title="Написать менеджеру" className={className}>{children}</Link>;
}
