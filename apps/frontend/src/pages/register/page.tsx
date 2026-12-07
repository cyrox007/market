import { useEffect } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ChevronRight } from 'lucide-react';
import RegisterForm from '../../components/auth/RegisterForm';
import { useAuth } from '../../hooks/useAuth';
import { usePageSeo } from '../../hooks/usePageSeo';
import { safeNext, withNext } from '../../lib/safe-next';
import { buildTitle } from '../../constants/seo';

export default function Register() {
  const navigate = useNavigate();
  const next = safeNext(useSearchParams()[0].get('next'));
  const { isAuthenticated } = useAuth();
  const onSuccess = () => navigate(next ?? '/account');

  useEffect(() => {
    if (isAuthenticated) navigate(next ?? '/account');
  }, [isAuthenticated, navigate, next]);

  usePageSeo({
    title: buildTitle('Регистрация'),
    description: 'Регистрация в интернет-магазине Светофор-Мебель.',
    image: '/logo.png',
    robots: 'noindex, follow',
    open_graph_title: buildTitle('Регистрация'),
    locale: 'ru_RU',
  });

  return (
    <div className="mx-auto max-w-md px-4 py-12">
      <nav aria-label="Хлебные крошки" className="mb-6 flex items-center gap-2 text-14">
        <Link to="/" className="text-ink-secondary hover:text-brand-green">
          Главная
        </Link>
        <ChevronRight className="size-4 text-ink-secondary" aria-hidden="true" />
        <span aria-current="page">Регистрация</span>
      </nav>
      <div className="rounded-card border border-surface-border p-8 max-vsm:p-4">
        <h1 className="mb-6 text-24 font-semibold">Регистрация</h1>
        <RegisterForm onSuccess={onSuccess} switchTo={withNext('/login', next)} />
      </div>
    </div>
  );
}
