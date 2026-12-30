import { useCallback, useEffect, useRef, useState } from 'react';
import { ImagePlus } from 'lucide-react';
import { useLocation, useNavigate } from 'react-router-dom';
import { Button, Checkbox, Modal } from '../../../components/ui/primitives';
import {
  api,
  type RoomPreparation,
  type RoomPreparationAvailability,
  type VisualizationReference,
} from '../../../lib/api';
import { withNext } from '../../../lib/safe-next';

const MAX_PHOTO_BYTES = 8 * 1024 * 1024;
const statusLabel: Record<RoomPreparation['status'], string> = {
  uploading: 'Фото сохраняется',
  queued: 'Проверяем фото и выбранный товар',
  prepared: 'Фото подготовлено',
  failed: 'Не удалось подготовить фото',
  cancelled: 'Доступ к фото закрыт',
};
const generationLabel = {
  queued: 'Визуализация ожидает обработки',
  submitting: 'Передаём запрос на визуализацию',
  accepted: 'Создаётся визуализация',
  completed: 'Визуализация готова',
  failed: 'Визуализацию создать не удалось',
  unknown: 'Не удалось подтвердить результат запроса. Повтор автоматически не отправляется.',
};
const generationPending = (project: RoomPreparation) =>
  ['uploading', 'queued'].includes(project.status) ||
  ['queued', 'submitting', 'accepted'].includes(project.generation_status ?? '');
const referenceMessage: Record<VisualizationReference['status'], string> = {
  candidate: '',
  no_own_photo: 'У этого товара пока нет подходящей собственной фотографии.',
  inherited_photo_only:
    'Для выбранного варианта есть только общее фото. Пока нельзя уверенно сохранить именно его цвет.',
  no_usable_photo: 'Фото этого товара пока не подходит для примерки.',
  bundle_not_supported: 'Примерка комплекта пока не подключена.',
};
function errorMessage(error: unknown): string {
  const status = (error as { status?: number } | null)?.status;
  if (status === 401 || status === 419) return 'Сеанс изменился. Откройте окно заново.';
  if (status === 429) return 'Слишком много попыток. Немного подождите или удалите ненужное фото.';
  if (status === 422)
    return 'Проверьте фото и выбранный товар. Если фото товара изменилось, откройте окно заново.';
  if (status === 404 || status === 410) return 'Фото или выбранный товар больше недоступны.';
  if (status === 409) return 'Эта попытка уже связана с другим фото. Выберите файл заново.';
  return 'Не удалось завершить действие. Попробуйте ещё раз.';
}
async function bounded<T>(
  controller: AbortController,
  run: (signal: AbortSignal) => Promise<T>,
): Promise<T> {
  const timer = setTimeout(() => controller.abort(), 20_000);
  try {
    return await run(controller.signal);
  } finally {
    clearTimeout(timer);
  }
}
function uniqueKey(): string {
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) =>
    n.toString(16).padStart(2, '0'),
  ).join('');
}
interface Props {
  skuId: number | null;
  productName: string;
  isAuthenticated: boolean;
  isAuthLoading: boolean;
}

/** A technical pilot, mounted only by explicit deployment configuration. No generation button. */
export default function InteriorPreparationControl({
  skuId,
  productName,
  isAuthenticated,
  isAuthLoading,
}: Props) {
  const navigate = useNavigate();
  const location = useLocation();
  const [open, setOpen] = useState(false);
  const [availability, setAvailability] = useState<RoomPreparationAvailability | null>(null);
  const [reference, setReference] = useState<VisualizationReference | null>(null);
  const [projects, setProjects] = useState<RoomPreparation[]>([]);
  const [projectsLoaded, setProjectsLoaded] = useState(false);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [consent, setConsent] = useState(false);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [generatedPreview, setGeneratedPreview] = useState<string | null>(null);
  const [preview, setPreview] = useState<string | null>(null);
  const [pollStopped, setPollStopped] = useState(false);
  const operation = useRef<AbortController | null>(null);
  const attempt = useRef<string | null>(null);
  const mounted = useRef(true);
  const project = projects.find((item) => item.id === selectedId) ?? null;
  const previewable = Boolean(project && ['queued', 'prepared', 'failed'].includes(project.status));
  const referenceChanged = Boolean(
    project &&
    reference &&
    !reference.references.some(
      (item) => item.media_id === project.media_id && item.sha256 === project.reference_sha256,
    ),
  );

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      operation.current?.abort();
    };
  }, []);
  const acceptProject = useCallback(
    (next: RoomPreparation) => {
      if (next.product_id !== skuId) {
        setError('Ответ относится к другому товару. Откройте окно заново.');
        return;
      }
      setProjects((rows) => [next, ...rows.filter((row) => row.id !== next.id)]);
    },
    [skuId],
  );

  useEffect(() => {
    if (!open || busy || skuId === null || !isAuthenticated) return;
    const controller = new AbortController();
    let active = true;
    setLoading(true);
    setProjectsLoaded(false);
    setAvailability(null);
    setReference(null);
    // Existing projects are still removable even if the current reference is no longer available.
    void Promise.allSettled([
      bounded(controller, (signal) => api.roomPreparation.availability(signal)),
      bounded(controller, (signal) => api.roomPreparation.references(skuId, signal)),
      bounded(controller, (signal) => api.roomPreparation.projects(skuId, signal)),
    ]).then(([available, candidate, existing]) => {
      if (!active) return;
      setLoading(false);
      if (available.status === 'fulfilled' && typeof available.value.csrf_token === 'string')
        setAvailability(available.value);
      else setError('Не удалось проверить доступность подготовки.');
      if (
        candidate.status === 'fulfilled' &&
        candidate.value.product_id === skuId &&
        Array.isArray(candidate.value.references)
      )
        setReference(candidate.value);
      else if (candidate.status === 'rejected') setError(errorMessage(candidate.reason));
      if (existing.status === 'fulfilled' && Array.isArray(existing.value.data)) {
        const rows = existing.value.data.filter((row) => row.product_id === skuId);
        setProjects(rows);
        setProjectsLoaded(true);
        if (rows.length) {
          setFile(null);
          setConsent(false);
          attempt.current = null;
        }
        setSelectedId((id) => (rows.some((row) => row.id === id) ? id : (rows[0]?.id ?? null)));
      } else
        setError(
          existing.status === 'rejected'
            ? errorMessage(existing.reason)
            : 'Не удалось получить сохранённые фото.',
        );
    });
    return () => {
      active = false;
      controller.abort();
    };
  }, [open, busy, skuId, isAuthenticated]);

  useEffect(() => {
    setPreview(null);
    if (!open || busy || loading || !project || !previewable) return;
    const controller = new AbortController();
    let active = true;
    let url: string | null = null;
    void bounded(controller, (signal) => api.roomPreparation.photo(project.id, signal))
      .then((blob) => {
        if (!active) return;
        url = URL.createObjectURL(blob);
        setPreview(url);
      })
      .catch(() => {
        /* The private photo may already have expired or been removed. */
      });
    return () => {
      active = false;
      controller.abort();
      if (url) URL.revokeObjectURL(url);
    };
    // Do not fetch a fresh blob on every incidental render.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, busy, loading, project?.id, previewable]);

  useEffect(() => {
    setGeneratedPreview(null);
    if (!open || busy || loading || !project?.generated || project.generation_status !== 'completed') return;
    const controller = new AbortController();
    let active = true;
    let url: string | null = null;
    void bounded(controller, (signal) => api.roomPreparation.result(project.id, signal))
      .then((blob) => {
        if (!active) return;
        url = URL.createObjectURL(blob);
        setGeneratedPreview(url);
      })
      .catch(() => { if (active) setError('Не удалось открыть сохранённую визуализацию.'); });
    return () => {
      active = false;
      controller.abort();
      if (url) URL.revokeObjectURL(url);
    };
  }, [open, busy, loading, project?.id, project?.generated, project?.generation_status]);

  useEffect(() => {
    setPollStopped(false);
    if (!open || busy || loading || !project || !generationPending(project))
      return;
    const controller = new AbortController();
    let timer: ReturnType<typeof setTimeout>;
    let active = true;
    let count = 0;
    const poll = async () => {
      try {
        const next = await bounded(controller, (signal) =>
          api.roomPreparation.get(project.id, signal),
        );
        if (!active) return;
        acceptProject(next);
        if (next.product_id !== skuId || !generationPending(next)) return;
        if (++count < 10) timer = setTimeout(() => void poll(), next.status === 'prepared' ? 10000 : 2000);
        else setPollStopped(true);
      } catch (reason) {
        if (active) {
          setPollStopped(true);
          setError(errorMessage(reason));
        }
      }
    };
    timer = setTimeout(() => void poll(), project.status === 'prepared' ? 10000 : 2000);
    return () => {
      active = false;
      controller.abort();
      clearTimeout(timer);
    };
    // A queued status is stable; reset only on the selected project/state or explicit operation.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, busy, loading, project?.id, project?.status, project?.generation_status, skuId, acceptProject]);

  const start = () => {
    if (skuId === null || isAuthLoading) return;
    if (!isAuthenticated) {
      navigate(withNext('/login', `${location.pathname}${location.search}`));
      return;
    }
    setError('');
    setLoading(!busy);
    setOpen(true);
  };
  const chooseFile = (next: File | null) => {
    setError('');
    attempt.current = null;
    if (
      next &&
      (next.size < 1 ||
        next.size > MAX_PHOTO_BYTES ||
        (next.type && !['image/jpeg', 'image/png', 'image/webp'].includes(next.type)))
    ) {
      setFile(null);
      setError('Выберите фото JPEG, PNG или WebP до 8 МБ.');
      return;
    }
    setFile(next);
  };
  const close = () => {
    setOpen(false);
    if (!operation.current) {
      setFile(null);
      setConsent(false);
      attempt.current = null;
    }
  };
  const perform = async (fn: (controller: AbortController) => Promise<void>) => {
    if (operation.current) return;
    const controller = new AbortController();
    operation.current = controller;
    setBusy(true);
    setError('');
    try {
      await fn(controller);
    } catch (reason) {
      if (mounted.current) setError(errorMessage(reason));
    } finally {
      operation.current = null;
      if (mounted.current) setBusy(false);
    }
  };
  const submit = () => {
    if (
      !file ||
      !consent ||
      !projectsLoaded ||
      !availability?.preparation_enabled ||
      !reference ||
      reference.product_id !== skuId ||
      !reference.references[0] ||
      skuId === null ||
      project
    )
      return;
    const key = attempt.current ?? uniqueKey();
    attempt.current = key;
    void perform(async (controller) => {
      const next = await bounded(controller, (signal) =>
        api.roomPreparation.create(
          file,
          skuId,
          reference.references[0],
          availability.consent_version,
          availability.csrf_token,
          key,
          signal,
        ),
      );
      if (!mounted.current) return;
      if (next.product_id !== skuId || next.media_id !== reference.references[0].media_id) {
        setError('Ответ относится к другому товару.');
        return;
      }
      acceptProject(next);
      setSelectedId(next.id);
      setFile(null);
      setConsent(false);
      attempt.current = null;
    });
  };
  const refresh = () => {
    if (!project) return;
    void perform(async (controller) => {
      const next = await bounded(controller, (signal) =>
        api.roomPreparation.get(project.id, signal),
      );
      if (mounted.current) acceptProject(next);
    });
  };
  const remove = () => {
    if (!project || !availability) return;
    void perform(async (controller) => {
      const result = await bounded(controller, (signal) =>
        api.roomPreparation.cancel(project.id, availability.csrf_token, signal),
      );
      if (!mounted.current) return;
      setPreview(null);
      setGeneratedPreview(null);
      if (result?.cleanup_pending)
        acceptProject({ ...project, status: 'cancelled', cleanup_pending: true });
      else {
        const remaining = projects.filter((row) => row.id !== project.id);
        setProjects(remaining);
        setSelectedId(remaining[0]?.id ?? null);
      }
    });
  };

  return (
    <>
      <Button
        type="button"
        variant="outline"
        fullWidth
        className="mt-3"
        leftIcon={<ImagePlus aria-hidden="true" className="size-5" />}
        disabled={skuId === null || isAuthLoading}
        onClick={start}
      >
        Примерить в своей комнате
      </Button>
      <Modal open={open} onClose={close} title="Примерка в интерьере">
        <div className="flex flex-col gap-3 text-14" aria-busy={loading || busy}>
          <p className="font-medium text-ink">
            {reference?.name ?? productName}
            {reference?.sku && (
              <span className="ml-2 text-12 text-ink-secondary">Артикул {reference.sku}</span>
            )}
          </p>
          <p className="text-ink-secondary">
            Визуализация будет приблизительной. Форма, оттенок и масштаб могут отличаться.
          </p>
          <p role="status" className="rounded-btn bg-surface-grey p-3 text-ink">
            {availability?.generation === 'available'
              ? 'После вашего согласия будет создана одна приблизительная визуализация выбранного товара.'
              : 'Генерация пока не подключена. Сейчас доступна только локальная подготовка фото.'}
          </p>
          {loading && <p role="status">Проверяем выбранный товар…</p>}
          {error && (
            <p role="alert" className="text-brand-red">
              {error}
            </p>
          )}
          {!loading && !availability?.preparation_enabled && (
            <p className="text-ink-secondary">Подготовка временно недоступна.</p>
          )}
          {projects.length > 1 && (
            <label className="flex flex-col gap-1">
              Сохранённые фото
              <select
                className="rounded-btn border border-surface-border p-2"
                value={selectedId ?? ''}
                disabled={busy}
                onChange={(event) => setSelectedId(event.target.value)}
              >
                {projects.map((row, index) => (
                  <option key={row.id} value={row.id}>
                    Фото {index + 1} — {statusLabel[row.status]}
                  </option>
                ))}
              </select>
            </label>
          )}
          {project ? (
            <>
              <p role="status" className="font-medium">
                {statusLabel[project.status]}
                {project.status === 'prepared' && !project.generation_status ? '. Это не результат генерации.' : '.'}
              </p>
              {project.generation_status && <p role="status">{generationLabel[project.generation_status]}</p>}
              {project.status === 'prepared' && !project.generation_status && availability?.generation === 'available' && (
                <p>Это фото было подготовлено локально. Для визуализации с новым согласием удалите его и выберите фото снова.</p>
              )}
              {generatedPreview && project.generated && (
                <figure>
                  <img src={generatedPreview} alt="Приблизительная визуализация выбранного товара в комнате" className="max-h-96 w-full rounded-btn object-contain" />
                  <figcaption className="text-ink-secondary">Приблизительное изображение, не точный размер или гарантия соответствия оттенка.</figcaption>
                </figure>
              )}
              {preview && (
                <img
                  src={preview}
                  alt="Ваше подготовленное фото комнаты"
                  className="max-h-64 w-full rounded-btn object-contain"
                />
              )}
              {referenceChanged && (
                <p role="alert">
                  Фото выбранного товара изменилось. Сохранённая подготовка не будет подменена
                  другим вариантом; удалите её и подготовьте заново.
                </p>
              )}
              {project.cleanup_pending && <p>Фото недоступно; удаление файла будет повторено.</p>}
              {project.status === 'failed' && (
                <p>Удалите фото и попробуйте заново после проверки товара.</p>
              )}
              <div className="flex flex-wrap gap-2">
                {pollStopped && (
                  <Button variant="outline" type="button" onClick={refresh} disabled={busy}>
                    Проверить состояние
                  </Button>
                )}
                <Button
                  variant="outline"
                  type="button"
                  onClick={remove}
                  disabled={busy || !availability}
                >
                  {project.cleanup_pending ? 'Повторить удаление' : 'Удалить фото'}
                </Button>
              </div>
            </>
          ) : (
            !loading &&
            availability?.preparation_enabled &&
            projectsLoaded && (
              <>
                {reference?.status !== 'candidate' || !reference.references.length ? (
                  <p>
                    {reference
                      ? referenceMessage[reference.status] || 'Нет пригодного фото товара.'
                      : 'Нет пригодного фото товара.'}
                  </p>
                ) : (
                  <form
                    className="flex flex-col gap-3"
                    onSubmit={(event) => {
                      event.preventDefault();
                      submit();
                    }}
                  >
                    <label className="flex flex-col gap-2 font-medium">
                      Фото вашей комнаты
                      <input
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        className="max-w-full rounded-btn border border-surface-border p-2 text-14"
                        disabled={busy}
                        onChange={(event) => chooseFile(event.target.files?.[0] ?? null)}
                      />
                    </label>
                    {file && <p className="break-all text-ink-secondary">Выбрано: {file.name}</p>}
                    <p className="text-ink-secondary">
                      JPEG, PNG или WebP, до 8 МБ. Не добавляйте фотографии с личными документами
                      или людьми.
                    </p>
                    <Checkbox
                      checked={consent}
                      onChange={setConsent}
                      disabled={busy}
                      label={availability.consent_description}
                    />
                    <Button fullWidth type="submit" isLoading={busy} disabled={!file || !consent}>
                      {availability?.generation === 'available' ? 'Создать визуализацию' : 'Подготовить фото'}
                    </Button>
                  </form>
                )}
              </>
            )
          )}
        </div>
      </Modal>
    </>
  );
}
