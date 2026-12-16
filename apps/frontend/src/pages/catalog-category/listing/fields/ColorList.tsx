import type { CatalogColorFacet } from '../../../../lib/api';
import CheckboxList, { type CheckboxOption } from '../all-filters/CheckboxList';

interface ColorListProps {
  colors?: CatalogColorFacet[];
  selected: string[];
  onChange: (colors: string[]) => void;
}

export default function ColorList({ colors = [], selected, onChange }: ColorListProps) {
  const options = new Map<string, CheckboxOption>();
  for (const { slug, name, hex, count } of colors) {
    if (slug) options.set(slug, { slug, name: name || slug, hex, count });
  }
  for (const slug of selected) {
    if (!options.has(slug)) options.set(slug, { slug, name: slug });
  }

  return <CheckboxList options={[...options.values()]} value={selected} onChange={onChange} />;
}
