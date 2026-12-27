import unittest
import xml.etree.ElementTree as ET
from navigation_geometry import check_navigation_geometry


def nav(y, bottom):
    # Coordinates from actual failing API36 UI dump 06-denied.xml (1080x1920,360 dpi),
    # or an inset target fixture with the same width/height.
    return [ET.Element('node', {'class':'android.widget.Button','clickable':'true',
        'content-desc':label,'bounds':f'[{x},{y}][{x+360},{bottom}]'})
        for x,label in [(0,'Заказы'),(360,'Уведомления (1)'),(720,'Настройки')]]


class NavigationGeometryTest(unittest.TestCase):
    def test_observed_overlap_rejected(self):
        with self.assertRaisesRegex(RuntimeError,'overlaps system area'):
            check_navigation_geometry(nav(1803,1911),1080,1920,360)

    def test_inset_controls_pass(self):
        check_navigation_geometry(nav(1695,1803),1080,1920,360)

    def test_missing_control_rejected(self):
        with self.assertRaisesRegex(RuntimeError,'Missing native navigation'):
            check_navigation_geometry(nav(1695,1803)[:2],1080,1920,360)


if __name__ == '__main__':
    unittest.main()
