#!/usr/bin/env python3
"""Compare A05 and A06 outputs; emit readable Markdown without hiding failed runs."""
import json
import statistics
import sys
from pathlib import Path

def stats(values):
    actual=[v for v in values if v is not None]
    if not actual: return 'нет'
    display=lambda n:f'{n:.1f}'.removesuffix('.0')
    med=display(statistics.median(actual))
    span=f'{display(min(actual))}–{display(max(actual))}'
    suffix=f' ({len(actual)}/{len(values)})' if len(actual)!=len(values) else ''
    return f'{med} [{span}]{suffix}'

def summary(m, case, width):
    rows=[r for r in m['rows'] if r['id']==case and r['width']==width]
    data=[c for r in rows for c in r.get('cycles',[])]
    n=len(rows)
    yes=lambda key:sum(c[key] for c in data)
    blank=lambda c:any(not v['count'] for v in c['samples'])
    requests=lambda k:stats([c['requestCounts'][k] for c in data])
    return [
        str(n), '/'.join(sorted(set(f"{len(c['before']['ids'])}→{len(c['after']['ids'])}" for c in data))),
        str(yes('sameIds'))+'/'+str(len(data)),
        stats([c['listMs'] for c in data]),stats([c['anchorMs'] for c in data]),stats([c['anchorError'] for c in data]),
        f"{requests('products')} / {requests('facets')} / {requests('search')}",
        stats([c['bytes'] for c in data]),str(sum(blank(c) for c in data)),
        str(sum(any(not v['count'] and v['skeleton'] for v in c['samples']) for c in data)),
        str(yes('jump')),str(sum(bool(r.get('errors') or r.get('error')) for r in rows)),
    ]

base,candidate=(json.loads(Path(p).read_text()) for p in sys.argv[1:3])
print('# A05 → A06: браузерное сравнение')
print(f"\nA05: `{base['sha']}`, A06: `{candidate['sha']}`; Chromium {candidate['browser']}.")
print('Медианы [мин–макс], отдельно доля успешного определения при наличии null. Синтетический HTTP API, не production. Параллельные прогоны влияют на время rAF, поэтому небольшие различия по времени не являются доказанным ускорением.')
print('\n| Сценарий | Ширина | Версия | Прогоны | Товары до→после | Те же IDs и порядок | Список, мс | Якорь, мс | Ошибка якоря, px | HTTP товары / фасеты / поиск | Байты JSON | Нет карточек в первом/промежуточном кадре | Пустой скелетон | Кадр у начала страницы | Ошибки JS/гидратации |')
print('| --- | ---: | --- | ---: | --- | --- | --- | --- | --- | --- | ---: | ---: | ---: | ---: | ---: |')
for case in ('03','08'):
    for width in (390,1440):
        for version,m in [('A05',base),('A06',candidate)]:
            print('| '+' | '.join([case,str(width),version]+summary(m,case,width))+' |')
