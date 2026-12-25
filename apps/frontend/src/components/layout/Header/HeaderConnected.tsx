import { useMemo, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import Header from './Header';
import LocationModal from '../../LocationModal';
import type { HeaderCategory } from './bars/CategoryBar';
import type { MenuSection } from './lib/menu-types';
import { toMenuSections } from './lib/menu-sections';
import { useCategoryTree } from '../../../hooks/useCategoryTree';
import { useRoomTree } from '../../../hooks/useRoomTree';
import { useCounters } from '../../../hooks/useCounters';
import ProfileMenu, { type AccountMenuLevel } from './menu/ProfileMenu';
import { useRegion } from '../../../hooks/useRegion';
import { usePublicContact } from '../../../hooks/usePublicContact';
import { resolvePublicContact } from '../../../lib/public-contact';
import type { Category } from '../../../lib/api';
import type { AuthMode } from '../../auth/AuthSheet';

/**
 * Шапка, подключённая к данным. Сам `Header` остаётся без зависимостей, чтобы
 * его можно было смотреть в песочнице без бэкенда.
 *
 * Что откуда берётся и что осталось нерешённым — market-docs/14-header-wiring.md.
 */

const toCategoryLink = (category: Category) => ({
  to: `/catalog/${category.slug}`,
  label: category.name,
});

export default function HeaderConnected({ onAuth, accountLevel, onAccountLevel, unreadCount }: { onAuth: (mode: AuthMode) => void; accountLevel?: AccountMenuLevel; onAccountLevel?: (level: AccountMenuLevel) => void; unreadCount?: number }) {
  const navigate = useNavigate();
  const { categories } = useCategoryTree();
  const { rooms } = useRoomTree();
  const { cartCount, wishlistCount, compareCount } = useCounters();
  const { locality } = useRegion();
  const { contact } = usePublicContact();
  const publicContact = resolvePublicContact(contact);
  const [isCityModalOpen, setCityModalOpen] = useState(false);

  const categoryBar = useMemo<HeaderCategory[]>(
    // Только категории из админки: «Акция» и «Сток» теперь там же — market-docs/39
    () => categories.map(toCategoryLink),
    [categories],
  );

  const catalogSections = useMemo<MenuSection[]>(
    () => toMenuSections(categories, '/catalog'),
    [categories],
  );

  const roomsSections = useMemo<MenuSection[]>(() => toMenuSections(rooms, '/rooms'), [rooms]);

  return (
    <>
      <Header
        phone={publicContact.phone}
        phoneHref={publicContact.phoneHref}
        schedule={publicContact.hours.join(' · ') || null}
        city={locality?.name ?? 'Выберите город'}
        onCityClick={() => { onAccountLevel?.(null); setCityModalOpen(true); }}
        categories={categoryBar}
        catalogSections={catalogSections}
        roomsSections={roomsSections}
        onSearch={(query) => {
          const trimmed = query.trim();
          if (trimmed) navigate(`/search?q=${encodeURIComponent(trimmed)}`);
        }}
        compareCount={compareCount}
        wishlistCount={wishlistCount}
        cartCount={cartCount}
        profileAction={<ProfileMenu onAuth={onAuth} level={accountLevel} onLevel={onAccountLevel} unreadCount={unreadCount} />}
      />

      <LocationModal isOpen={isCityModalOpen} onClose={() => setCityModalOpen(false)} />
    </>
  );
}
