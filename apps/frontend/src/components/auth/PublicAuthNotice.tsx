import { Link } from 'react-router-dom';

export default function PublicAuthNotice({
  title,
  retry,
  embedded = false,
}: {
  title: string;
  retry?: () => unknown;
  embedded?: boolean;
}) {
  const Container = embedded ? 'div' : 'main';
  return (
    <Container className={embedded ? 'py-4 text-center' : 'mx-auto max-w-md px-4 py-12'}>
      <p role="status" className="mb-6 text-lg">
        {title}
      </p>
      {retry && (
        <button type="button" onClick={retry} className="mr-4 underline">
          Повторить
        </button>
      )}
      {!embedded && (
        <Link to="/" className="underline">
          На главную
        </Link>
      )}
    </Container>
  );
}
