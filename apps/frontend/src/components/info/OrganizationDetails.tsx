import type { PublicOrganization } from '../../lib/api';

const labels: [keyof PublicOrganization, string][] = [
  ['full_name', 'Полное наименование'],
  ['short_name', 'Сокращённое наименование'],
  ['inn', 'ИНН'],
  ['kpp', 'КПП'],
  ['ogrn', 'ОГРН'],
  ['okpo', 'ОКПО'],
  ['legal_address', 'Юридический адрес'],
  ['factual_address', 'Фактический адрес'],
  ['postal_address', 'Почтовый адрес'],
  ['director', 'Руководитель'],
];

export default function OrganizationDetails({
  organization,
}: {
  organization?: PublicOrganization;
}) {
  return (
    <dl className="divide-y divide-surface-border rounded-card border border-surface-border">
      {labels.map(([key, label]) => (
        <div key={key} className="grid grid-cols-1 gap-1 p-4 sm:grid-cols-[minmax(0,1fr)_2fr]">
          <dt className="text-14 text-ink-secondary">{label}</dt>
          <dd className="min-w-0 break-words font-medium">
            {organization?.[key]?.trim() || 'Уточняется'}
          </dd>
        </div>
      ))}
    </dl>
  );
}
