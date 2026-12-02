import { Link } from 'react-router-dom';
import useSWR from 'swr';
import { usePageSeo } from '../../hooks/usePageSeo';
import { buildTitle } from '../../constants/seo';
import { api } from '../../lib/api';
import {
  Award,
  BookOpen,
  CircleHelp,
  Download,
  Eye,
  FileChartColumn,
  FileSpreadsheet,
  FileText,
  Info,
  Mail,
  Phone,
  ShieldCheck,
  Wrench,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

// Явные классы необходимы для статического сканирования Tailwind.
const DOC_COLORS: Record<string, { header: string; icon: string; bg: string; text: string }> = {
  red: { header: 'bg-red-50', icon: 'bg-red-600', bg: 'bg-red-100', text: 'text-red-600' },
  yellow: { header: 'bg-yellow-50', icon: 'bg-yellow-600', bg: 'bg-yellow-100', text: 'text-yellow-600' },
  green: { header: 'bg-green-50', icon: 'bg-green-600', bg: 'bg-green-100', text: 'text-green-600' },
};
const CATEGORY_ICONS: Record<string, LucideIcon> = {
  'file-text': FileText,
  award: Award,
  'shield-check': ShieldCheck,
  'book-open': BookOpen,
  wrench: Wrench,
  'file-chart-column': FileChartColumn,
};
const FILE_ICONS: Record<string, LucideIcon> = { xls: FileSpreadsheet, xlsx: FileSpreadsheet };

function formatSize(bytes: number): string {
  const format = (n: number) => n.toLocaleString('ru-RU', { maximumFractionDigits: 1 });
  if (bytes >= 1024 * 1024) return `${format(bytes / (1024 * 1024))} МБ`;
  if (bytes >= 1024) return `${format(bytes / 1024)} КБ`;
  return `${bytes} Б`;
}

export default function Documents() {
  const { data, error, mutate } = useSWR('/api/documents', api.documents.get, {
    revalidateOnMount: true,
  });
  const page = data?.page;
  usePageSeo(page?.seo ?? {
    title: buildTitle('Документы'),
    description: 'Документы интернет-магазина Светофор-Мебель.',
    image: '/logo.png',
    robots: 'index, follow',
    open_graph_title: buildTitle('Документы'),
    locale: 'ru_RU',
  });

  if (error || !data || !page) {
    return (
      <div className="min-h-screen bg-white">
        <div className="max-w-7xl mx-auto px-4 py-16 text-center" role="status">
          {error ? (
            <>
              <p className="text-gray-700 mb-4">Не удалось загрузить документы.</p>
              <button onClick={() => void mutate()} className="text-red-600 font-medium hover:underline">
                Повторить загрузку
              </button>
            </>
          ) : (
            <p className="text-gray-600">Загрузка документов…</p>
          )}
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-white">
      <div className="bg-gradient-to-r from-red-600 to-yellow-500 text-white py-20">
        <div className="max-w-7xl mx-auto px-4 text-center">
          <h1 className="text-5xl font-bold mb-4">{page.hero_title}</h1>
          {page.hero_description && <p className="text-xl opacity-90">{page.hero_description}</p>}
        </div>
      </div>

      <div className="max-w-7xl mx-auto px-4 py-16">
        {(page.info_title || page.info_text) && (
          <div className="bg-blue-50 border-2 border-blue-600 rounded-2xl p-8 mb-12">
            <div className="flex items-start gap-4">
              <div className="w-16 h-16 bg-blue-600 rounded-full flex items-center justify-center flex-shrink-0">
                <Info className="size-[1em] text-3xl text-white" />
              </div>
              <div>
                {page.info_title && <h2 className="text-2xl font-bold mb-3">{page.info_title}</h2>}
                {page.info_text && <p className="text-gray-700 text-lg whitespace-pre-line">{page.info_text}</p>}
              </div>
            </div>
          </div>
        )}

        <div className="space-y-8">
          {data.categories.length === 0 && (
            <p className="rounded-2xl border border-gray-200 p-8 text-center text-gray-600">
              Документы пока не опубликованы.
            </p>
          )}
          {data.categories.map((category) => {
            const colors = DOC_COLORS[category.color] ?? DOC_COLORS.red;
            const CategoryIcon = CATEGORY_ICONS[category.icon] ?? FileText;
            return (
              <div key={category.id} className="bg-white border border-gray-200 rounded-2xl overflow-hidden">
                <div className={`${colors.header} p-6 border-b border-gray-200`}>
                  <div className="flex items-center gap-4">
                    <div className={`w-14 h-14 ${colors.icon} rounded-full flex items-center justify-center flex-shrink-0`}>
                      <CategoryIcon className="size-[1em] text-2xl text-white" />
                    </div>
                    <h2 className="text-2xl font-bold">{category.title}</h2>
                  </div>
                </div>
                <div className="p-6 grid grid-cols-1 md:grid-cols-2 gap-4">
                  {category.files.map((file) => {
                    const FileIcon = FILE_ICONS[file.format.toLowerCase()] ?? FileText;
                    return (
                      <div key={file.id} className="flex items-center justify-between p-4 bg-gray-50 rounded-lg hover:bg-gray-100 transition-colors">
                        <div className="flex items-center gap-4 flex-1 min-w-0">
                          <div className={`w-12 h-12 ${colors.bg} rounded-lg flex items-center justify-center flex-shrink-0`}>
                            <FileIcon className={`size-[1em] text-2xl ${colors.text}`} />
                          </div>
                          <div className="flex-1 min-w-0">
                            <h3 className="font-semibold mb-1 break-words">{file.name}</h3>
                            <div className="flex items-center gap-3 text-sm text-gray-500">
                              <span>{file.format}</span><span>•</span><span>{formatSize(file.size_bytes)}</span>
                            </div>
                          </div>
                        </div>
                        <div className="flex gap-2 ml-4 shrink-0">
                          {file.can_preview && (
                            <a href={api.documents.fileUrl(file.id, 'view')} target="_blank" rel="noopener noreferrer"
                              aria-label={`Просмотреть: ${file.name}`} title="Просмотреть"
                              className="w-10 h-10 flex items-center justify-center border border-gray-300 rounded-lg hover:border-red-600 hover:bg-red-50">
                              <Eye className="size-[1em] text-xl text-red-600" />
                            </a>
                          )}
                          <a href={api.documents.fileUrl(file.id, 'download')}
                            aria-label={`Скачать: ${file.name}`} title="Скачать"
                            className="w-10 h-10 flex items-center justify-center border border-gray-300 rounded-lg hover:border-red-600 hover:bg-red-50">
                            <Download className="size-[1em] text-xl text-red-600" />
                          </a>
                        </div>
                      </div>
                    );
                  })}
                </div>
              </div>
            );
          })}
        </div>

        <div className="mt-16 grid grid-cols-1 md:grid-cols-3 gap-8">
          {(page.help_title || page.help_text || page.help_link_label) && (
            <div className="bg-red-50 rounded-2xl p-8 text-center">
              <div className="w-16 h-16 bg-red-600 rounded-full flex items-center justify-center mx-auto mb-4">
                <CircleHelp className="size-[1em] text-3xl text-white" />
              </div>
              {page.help_title && <h3 className="text-xl font-bold mb-2">{page.help_title}</h3>}
              {page.help_text && <p className="text-gray-600 mb-4">{page.help_text}</p>}
              {page.help_link_label && (
                <Link to="/contacts" className="text-red-600 font-medium hover:underline">{page.help_link_label}</Link>
              )}
            </div>
          )}
          {page.email && (
            <div className="bg-yellow-50 rounded-2xl p-8 text-center">
              <div className="w-16 h-16 bg-yellow-600 rounded-full flex items-center justify-center mx-auto mb-4">
                <Mail className="size-[1em] text-3xl text-white" />
              </div>
              <h3 className="text-xl font-bold mb-2">Email</h3>
              <p className="text-gray-600 mb-4">Отправьте запрос на почту</p>
              <a href={`mailto:${page.email}`} className="text-yellow-600 font-medium hover:underline break-words">{page.email}</a>
            </div>
          )}
          {page.phone && (
            <div className="bg-green-50 rounded-2xl p-8 text-center">
              <div className="w-16 h-16 bg-green-600 rounded-full flex items-center justify-center mx-auto mb-4">
                <Phone className="size-[1em] text-3xl text-white" />
              </div>
              <h3 className="text-xl font-bold mb-2">Телефон</h3>
              <p className="text-gray-600 mb-4">Позвоните нам</p>
              <a href={`tel:${page.phone.replace(/[^+\d]/g, '')}`} className="text-green-600 font-medium hover:underline">{page.phone}</a>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
