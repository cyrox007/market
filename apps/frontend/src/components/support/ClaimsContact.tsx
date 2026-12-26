import { Link } from 'react-router-dom';
import { Mail, MessageCircle, Phone } from 'lucide-react';
import Button from '../ui/primitives/Button';
import { SupportLauncher } from './SupportLauncher';
import { usePublicContact } from '../../hooks/usePublicContact';
import { resolvePurposeContact } from '../../lib/public-contact';

export default function ClaimsContact() {
  const { contact, error, mutate } = usePublicContact();
  const claims = resolvePurposeContact(contact, 'claims');
  return (
    <aside className="min-w-0 space-y-4 rounded-card bg-surface-grey p-6 max-vsm:p-4" aria-labelledby="claims-contact-heading">
      <div>
        <h2 id="claims-contact-heading" className="font-display text-24 font-semibold max-vsm:text-20">Центральная служба возвратов и претензий</h2>
        <p className="mt-2 text-16 leading-relaxed text-ink-secondary">Менеджер поможет уточнить способ дистанционного возврата, адрес приёма и дальнейшие действия. Не отправляйте товар по неподтверждённому адресу.</p>
      </div>
      {(claims.email || claims.phone) && <div className="flex flex-wrap gap-3">
        {claims.email && <a className="inline-flex min-w-0 max-w-full items-center gap-2 break-all rounded-btn border border-surface-border bg-surface px-4 py-3 text-ink hover:text-brand-green focus-visible:ring-2 focus-visible:ring-brand-green" href={'mailto:' + claims.email}><Mail className="size-5 shrink-0" aria-hidden="true"/><span className="min-w-0">{claims.email}</span></a>}
        {claims.phone && claims.phoneHref && <Button variant="outline" href={claims.phoneHref} leftIcon={<Phone size={18} aria-hidden="true"/>}>{claims.phone}</Button>}
      </div>}
      {!claims.email && <div role="status" className="text-14 text-ink-secondary">
        {error ? 'Не удалось загрузить выделенный адрес для претензий.' : 'Выделенный электронный адрес для претензий пока не указан.'}
        {error && <> <button className="underline" type="button" onClick={() => void mutate()}>Повторить</button></>}
        {' '}Доступны <Link to="/contacts" className="underline underline-offset-2 hover:text-brand-green">общие контакты компании</Link> и чат.
      </div>}
      <div className="flex flex-wrap gap-3 items-center">
        <SupportLauncher className="inline-flex h-11 max-w-full items-center justify-center gap-2 rounded-pill bg-brand-yellow px-6 text-14 font-medium text-ink transition-colors hover:bg-brand-green hover:text-ink-inverse focus-visible:ring-2 focus-visible:ring-brand-green"><MessageCircle size={18} aria-hidden="true"/>Написать менеджеру</SupportLauncher>
        <Link to="/contacts" className="text-14 underline underline-offset-2 hover:text-brand-green">Другие способы связи</Link>
      </div>
      <p className="text-14 text-ink-secondary">Обращение в чат передаёт вопрос менеджеру, но само по себе не отменяет заказ и не запускает возврат денег. Не передавайте банковские коды, пароли и реквизиты карты.</p>
    </aside>
  );
}
