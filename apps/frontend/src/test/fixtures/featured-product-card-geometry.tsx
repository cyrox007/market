import '../../index.css';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { SWRConfig } from 'swr';
import { RegionContext } from '../../contexts/region-context';
import { SSRContext } from '../../contexts/ssr-context';
import type { Product, ShippingLocation } from '../../lib/api';
import FeaturedProducts from '../../pages/home/components/FeaturedProducts';

const query = new URLSearchParams(location.search);
const count = Number(query.get('count'));
const region = { id: 7, name: 'Тестовая область', type: 'region' } as ShippingLocation;
const initialProducts = Number.isInteger(count)
  ? Array.from(
      { length: count },
      (_, i) => ({ id: i + 1, name: 'Истёкшая цена', price: 999_999 }) as Product,
    )
  : undefined;
const noop = () => {};

createRoot(document.getElementById('root')!).render(
  <MemoryRouter>
    <SWRConfig value={{ provider: () => new Map(), shouldRetryOnError: false }}>
      <RegionContext.Provider
        value={{
          region,
          locality: {
            externalId: 'fixture-destination',
            name: 'Тестовый город',
            label: 'Тестовый город',
            source: 'test',
          },
          locationReady: true,
          getRegionId: () => 7,
          selectLocality: noop,
          selectRegion: noop,
        }}
      >
        <SSRContext.Provider
          value={{ data: { region, home: { featuredProducts: initialProducts } } }}
        >
          <FeaturedProducts />
          <div data-banner-position className="h-52 bg-surface-grey">
            Следующий блок
          </div>
        </SSRContext.Provider>
      </RegionContext.Provider>
    </SWRConfig>
  </MemoryRouter>,
);
