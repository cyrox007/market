import { FileQuestion } from 'lucide-react';
import CollectionEmptyState from '../components/catalog/CollectionEmptyState';
import Button from '../components/ui/primitives/Button';
import { buildTitle } from '../constants/seo';
import { usePageSeo } from '../hooks/usePageSeo';
import { PAGE_CONTAINER } from '../lib/layout';

export default function NotFound() {
  const title = 'Страница не найдена';
  const description = 'Проверьте адрес или выберите товары в каталоге.';
  usePageSeo({
    title: buildTitle(title),
    description,
    image: '/logo.png',
    open_graph_title: buildTitle(title),
    locale: 'ru_RU',
    robots: 'noindex, follow',
  });

  return (
    <div className={`${PAGE_CONTAINER} py-12 text-ink max-vsm:py-6`}>
      <CollectionEmptyState
        page
        title={title}
        description={description}
        icon={<FileQuestion className="size-8" strokeWidth={1.6} />}
      >
        <Button to="/" variant="ghost" size="sm">На главную</Button>
      </CollectionEmptyState>
    </div>
  );
}
