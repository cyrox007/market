import { useNavigate } from 'react-router-dom';
import { useRoutes } from 'react-router-dom';
import { useEffect } from 'react';
import routes from './config';
import { useRouteHistoryScroll } from '../lib/catalog-listing/historyRestoration';

declare global {
  interface Window {
    REACT_APP_NAVIGATE: ReturnType<typeof useNavigate>;
  }
}

export function AppRoutes() {
  const element = useRoutes(routes);
  const navigate = useNavigate();
  useRouteHistoryScroll();

  useEffect(() => {
    window.REACT_APP_NAVIGATE = navigate;
  }, [navigate]);

  return <div className="page-transition-wrapper">{element}</div>;
}
