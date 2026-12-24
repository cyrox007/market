import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { buildTitle } from '../../constants/seo';
import { usePageSeo } from '../../hooks/usePageSeo';
import { usePublicAuthSettings } from '../../hooks/usePublicAuthSettings';

export default function RecoveryPage({ title, children }: { title: string; children: ReactNode }) {
  const { loginEnabled } = usePublicAuthSettings();
  usePageSeo({
    title: buildTitle(title),
    description: 'Восстановление пароля в интернет-магазине Светофор-Мебель.',
    image: '/logo.png',
    robots: 'noindex, follow',
    open_graph_title: buildTitle(title),
    locale: 'ru_RU',
  });

  return (
    <div className="mx-auto max-w-[452px] px-4 py-12 max-vsm:py-6">
      <section className="rounded-card border border-surface-border p-8 text-ink max-vsm:p-4">
        <h1 className="mb-6 text-center text-24 font-semibold max-vsm:text-20">{title}</h1>
        {children}
        <p className="mt-6 text-center text-14">
          <Link to={loginEnabled ? '/login' : '/'} className="text-brand-green underline">
            {loginEnabled ? 'Вернуться к входу' : 'На главную'}
          </Link>
        </p>
      </section>
    </div>
  );
}
