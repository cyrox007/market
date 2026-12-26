import { Link, useParams } from 'react-router-dom';
import useSWR from 'swr';
import LegalPageTemplate from '../../components/legal/LegalPageTemplate';
import { api } from '../../lib/api';
import { usePageSeo } from '../../hooks/usePageSeo';

export default function DocumentRevision() {
  const { id } = useParams<{ id: string }>();
  const validId = id && /^[1-9][0-9]*$/.test(id) && Number.isSafeInteger(Number(id)) ? Number(id) : null;
  const { data, error } = useSWR(validId === null ? null : ['document-revision', validId],
    () => api.documents.revision(validId!), { shouldRetryOnError: false, revalidateOnMount: true });
  const document = data?.document;
  usePageSeo({
    title: document?.name ?? 'Редакция документа',
    description: 'Опубликованная редакция из раздела документов.',
    robots: 'noindex, follow',
    canonical_url: null, image: null, open_graph_title: document?.name ?? 'Редакция документа', locale: 'ru_RU',
  });
  return (
    <LegalPageTemplate title={document?.name ?? 'Редакция документа'} breadcrumbLabel="Документы">
      {error || validId === null ? <p role="status">Редакция недоступна.</p>
        : !document ? <p role="status">Загрузка редакции…</p>
          : <>
            <p>Редакция {document.revision} · {document.published_at ? new Date(document.published_at).toLocaleDateString('ru-RU') : 'Дата не указана'}
              {document.archived_at ? ' · Архив' : ''}</p>
            <div className="whitespace-pre-wrap break-words">{document.body}</div>
            {document.has_file && <a className="underline" href={api.documents.fileUrl(document.id, 'download')}>Скачать файл редакции</a>}
          </>}
      <p><Link className="underline" to="/documents">К документам</Link></p>
    </LegalPageTemplate>
  );
}
