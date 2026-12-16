import { Input } from '../../../../components/ui/primitives';

interface SearchFieldProps {
  label: string;
  value: string;
  onChange: (value: string) => void;
}

/** Фильтр строкой поиска: товары, у которых значение атрибута содержит введённый текст */
export default function SearchField({ label, value, onChange }: SearchFieldProps) {
  return (
    <Input
      type="search"
      aria-label={label}
      placeholder="…"
      tone="outline"
      shape="field"
      inputSize="field"
      maxLength={100}
      wrapperClassName="w-full"
      value={value}
      onChange={(event) => onChange(event.target.value)}
    />
  );
}
