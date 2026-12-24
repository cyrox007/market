import { Component, type ErrorInfo, type ReactNode } from 'react';
import { TriangleAlert } from 'lucide-react';
import { Button } from './ui/primitives';
import { clearChunkReload, isChunkLoadError, reloadAfterChunkError } from '../lib/chunk-reload';

interface Props {
  children: ReactNode;
  embedded?: boolean;
  resetKey?: string;
}

interface State {
  hasError: boolean;
  isChunkError: boolean;
}

export default class ErrorBoundary extends Component<Props, State> {
  state: State = { hasError: false, isChunkError: false };

  static getDerivedStateFromError(error: unknown): State {
    return { hasError: true, isChunkError: isChunkLoadError(error) };
  }

  componentDidCatch(error: Error, info: ErrorInfo) {
    console.error('App error:', error, info.componentStack);
    if (isChunkLoadError(error)) reloadAfterChunkError();
  }

  componentDidUpdate(previousProps: Props) {
    if (this.state.hasError && previousProps.resetKey !== this.props.resetKey) {
      this.setState({ hasError: false, isChunkError: false });
    }
  }

  handleRetry = () => {
    clearChunkReload();
    window.location.reload();
  };

  render() {
    if (!this.state.hasError) {
      return this.props.children;
    }

    const Wrapper = this.props.embedded ? 'section' : 'main';
    const height = this.props.embedded ? 'min-h-[40vh]' : 'min-h-screen';
    return (
      <Wrapper role="alert" className={`grid ${height} place-items-center bg-surface px-4 py-8 text-ink`}>
        <div className="flex w-full max-w-xl flex-col items-center gap-4 rounded-popover bg-surface-grey px-6 py-12 text-center">
          <span className="grid size-[60px] place-items-center rounded-full bg-surface text-ink-secondary">
            <TriangleAlert className="size-8" aria-hidden />
          </span>
          <h1 className="text-24 font-bold max-vsm:text-20">Не удалось загрузить страницу</h1>
          <p className="text-14 text-ink-secondary">
            {this.state.isChunkError
              ? 'Обновите страницу — возможно, вышло обновление сайта.'
              : 'Произошла ошибка. Попробуйте обновить страницу.'}
          </p>
          <Button shape="rounded" size="lg" onClick={this.handleRetry}>Обновить</Button>
        </div>
      </Wrapper>
    );
  }
}
