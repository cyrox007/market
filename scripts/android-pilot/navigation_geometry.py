"""Native smoke guard against the observed Android system bar overlap."""
import re


def check_navigation_geometry(nodes, width, height, density):
    nav = [n for n in nodes if n.get('class') == 'android.widget.Button' and n.get('clickable') == 'true'
           and (n.get('content-desc', '') in ('Заказы', 'Настройки') or n.get('content-desc', '').startswith('Уведомления'))]
    if not nav:
        return  # unauthenticated screen
    if len(nav) != 3:
        raise RuntimeError('Missing native navigation control')
    margin = 16 * density / 160
    for n in nav:
        match = re.fullmatch(r'\[(\d+),(\d+)\]\[(\d+),(\d+)\]', n.get('bounds', ''))
        if match is None:
            raise RuntimeError('Invalid native navigation bounds')
        x, y, z, w = map(int, match.groups())
        if not (0 <= x < z <= width and 0 <= y < w <= height - margin):
            raise RuntimeError('Native navigation overlaps system area')
