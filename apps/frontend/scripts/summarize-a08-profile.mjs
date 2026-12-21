import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const dir = process.argv[2];
const read = name => JSON.parse(readFileSync(join(dir,name,'report.json'),'utf8'));
const base = read('baseline');
const change = read('chromium');
assert(base.baseline && !change.baseline);
const stat = values => {
  const x = values.filter(Number.isFinite).sort((a,b)=>a-b);
  if (!x.length) return 'н/п';
  const median = (x[Math.floor((x.length-1)/2)] + x[Math.floor(x.length/2)])/2;
  const f = n => Number(n.toFixed(2)).toString();
  return `${f(median)} [${f(x[0])}; ${f(x.at(-1))}]`;
};
const report = [
  '# A08: сравнение на синтетическом SSR-стенде',
  '',
  `База: \`${base.sha}\`; A08: \`${change.sha}\`. Chromium, 1024×680 CSS px.`,
  '',
  'Ячейки: медиана [минимум; максимум]. Холодный кеш: отдельный браузерный контекст. Тёплый: повторный проход в том же контексте. Медленный профиль: 150 мс, 2 Мбит/с вниз, 0,75 Мбит/с вверх. LCP относится к начальному просмотру, до «Показать ещё». Трафик учитывает ответы с ненулевым transferSize, память — JS heap страницы, не RSS браузера.',
  '',
  '| Товаров | Сеть / кеш | Запросы изображений, база → A08 | Байт, база → A08 | LCP, мс, база → A08 | CLS, база → A08 | JS heap, МиБ, база → A08 | Первое выбранное фото A08, мс |',
  '| ---: | --- | --- | --- | --- | --- | --- | --- |',
];
for(const profile of ['normal','slow']) {
  for(const cache of ['cold','warm']) {
    for(const target of [12,24,60]) {
      const match = list => list.filter(x=>x.target===target&&x.profile===profile&&x.cache===cache);
      const old = match(base.flow.scales);
      const next = match(change.flow.scales);
      assert.equal(old.length,next.length);
      assert(old.length>0);
      assert([...old,...next].every(x=>x.fullProductRequests===0));
      assert(next.every(x=>x.switching?.fullProductRequests===0 && x.switching?.repeatedRequests===0));
      const pair = fn => stat(old.map(fn))+' → '+stat(next.map(fn));
      report.push('| '+[target,profile+' / '+cache,pair(x=>x.networkImages),pair(x=>x.imageBytes),
        pair(x=>x.lcp),pair(x=>x.cls),pair(x=>x.jsHeapBytes/1048576),stat(next.map(x=>x.switching?.firstPhotoMs))].join(' | ')+' |');
    }
  }
}
report.push('', 'JSON в архиве содержит отдельные прогоны, число DOM-узлов, память движка и данные повторной загрузки кадра.', '');
const body=report.join('\n');
writeFileSync(join(dir,'comparison.md'),body);
console.log(body);
