import useSWR from 'swr';
import { api } from '../../../lib/api';

/** Only explicitly linked, published records for the exact selected product. */
export default function ConformityDocuments({ productId }: { productId: number | null }) {
  const { data, error, isValidating } = useSWR(productId === null ? null : ['conformity-documents', productId],
    () => api.documents.conformity(productId!), { shouldRetryOnError: false, revalidateOnMount: true });
  const documents = data?.documents ?? [];
  if (error || isValidating || !documents.length) return null;
  return (
    <section aria-label="Документы о соответствии" className="my-6 rounded-card border border-surface-border p-4">
      <h2 className="font-bold text-20">Документы о соответствии</h2>
      <ul className="mt-3 space-y-3">
        {documents.filter((document) => document.registry_url).map((document) => (
          <li key={document.id} className="break-words">
            <a className="underline" href={document.registry_url!} target="_blank" rel="noopener noreferrer">
              {document.kind === 'certificate' ? 'Сертификат' : 'Декларация'} {document.registration_number}
            </a>
            {document.valid_until && <p className="text-14 text-ink-secondary">Указанный срок до {new Date(document.valid_until).toLocaleDateString('ru-RU')}; подробности и статус — в реестре.</p>}
          </li>
        ))}
      </ul>
    </section>
  );
}
