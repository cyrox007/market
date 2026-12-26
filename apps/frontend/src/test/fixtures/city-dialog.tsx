import { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../index.css';
import LocationModal from '../../components/LocationModal';
import FirstVisitRegionModal from '../../components/FirstVisitRegionModal';
import { RegionProvider } from '../../contexts/RegionContext';

export function Harness() {
  const [manualOpen, setManualOpen] = useState(false);
  return (
    <RegionProvider>
      <main style={{minHeight:'150vh',padding:'1rem'}}>
        <h1>Товар</h1>
        <button type="button" onClick={() => setManualOpen(true)}>Выбрать город</button>
      </main>
      <FirstVisitRegionModal pathname="/" paused={manualOpen} onChoose={() => setManualOpen(true)} />
      <LocationModal isOpen={manualOpen} onClose={() => setManualOpen(false)} />
    </RegionProvider>
  );
}

createRoot(document.getElementById('root')!).render(<Harness />);
