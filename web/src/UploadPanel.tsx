import { useRef, useState } from 'react';

interface Props {
  busy: boolean;
  onFile: (file: File) => void;
}

export function UploadPanel({ busy, onFile }: Props) {
  const input = useRef<HTMLInputElement>(null);
  const [over, setOver] = useState(false);

  const pick = (files: FileList | null) => {
    const file = files?.[0];
    if (file) onFile(file);
  };

  return (
    <section
      className={`drop${over ? ' over' : ''}`}
      onDragOver={(e) => {
        e.preventDefault();
        setOver(true);
      }}
      onDragLeave={() => setOver(false)}
      onDrop={(e) => {
        e.preventDefault();
        setOver(false);
        pick(e.dataTransfer.files);
      }}
    >
      <h2>Upload an enrolment export</h2>
      <p className="muted">
        Choose a CSV file. Nothing is written to the database until you apply the import.
      </p>
      <input
        ref={input}
        type="file"
        accept=".csv,text/csv"
        hidden
        onChange={(e) => {
          pick(e.target.files);
          e.target.value = '';
        }}
      />
      <button type="button" className="primary" disabled={busy} onClick={() => input.current?.click()}>
        {busy ? 'Checking file…' : 'Choose CSV file'}
      </button>
      <p className="muted small">or drop it here</p>
    </section>
  );
}
