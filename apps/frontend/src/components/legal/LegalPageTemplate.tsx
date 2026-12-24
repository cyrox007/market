import { type ReactNode } from 'react';
import InfoPage from '../layout/InfoPage';

type LegalPageTemplateProps = {
  title: string;
  heroSubtitle?: string;
  breadcrumbLabel: string;
  children: ReactNode;
};

export default function LegalPageTemplate({
  title,
  heroSubtitle,
  breadcrumbLabel,
  children,
}: LegalPageTemplateProps) {
  return (
    <InfoPage title={title} label={breadcrumbLabel} description={heroSubtitle}>
        <article className="max-w-3xl space-y-4 text-16 leading-relaxed text-ink-secondary max-vsm:text-14 [&_h2]:mb-2 [&_h2]:mt-8 [&_h2]:text-20 [&_h2]:font-bold [&_h2]:text-ink [&_h2:first-child]:mt-0 [&_ol]:list-decimal [&_ol]:space-y-2 [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:space-y-2 [&_ul]:pl-5">
          {children}
        </article>
    </InfoPage>
  );
}
