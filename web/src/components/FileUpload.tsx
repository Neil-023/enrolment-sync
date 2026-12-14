import { useRef, useState } from 'react';
import type { ChangeEvent, DragEvent, FormEvent } from 'react';

interface FileUploadProps {
    isUploading: boolean;
    onUpload: (file: File) => Promise<void>;
}

export function FileUpload({ isUploading, onUpload }: FileUploadProps) {
    const inputRef = useRef<HTMLInputElement | null>(null);
    const [selectedFile, setSelectedFile] = useState<File | null>(null);
    const [isDragging, setIsDragging] = useState(false);

    const handleFileChange = (event: ChangeEvent<HTMLInputElement>) => {
        const file = event.target.files?.[0] ?? null;
        setSelectedFile(file);
        event.target.value = '';
    };

    const handleDragOver = (event: DragEvent<HTMLDivElement>) => {
        event.preventDefault();
        setIsDragging(true);
    };

    const handleDragLeave = () => {
        setIsDragging(false);
    };

    const handleDrop = (event: DragEvent<HTMLDivElement>) => {
        event.preventDefault();
        setIsDragging(false);
        const file = event.dataTransfer.files?.[0] ?? null;
        if (file !== null) {
            setSelectedFile(file);
        }
    };

    const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (selectedFile === null || isUploading) {
            return;
        }
        await onUpload(selectedFile);
    };

    const formatSize = (bytes: number): string => {
        if (bytes < 1024) {
            return `${bytes} B`;
        }
        if (bytes < 1024 * 1024) {
            return `${(bytes / 1024).toFixed(1)} KB`;
        }
        return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
    };

    return (
        <form className="upload-card" onSubmit={handleSubmit}>
            <div
                className={`dropzone ${isDragging ? 'dropzone--active' : ''}`}
                onDragOver={handleDragOver}
                onDragLeave={handleDragLeave}
                onDrop={handleDrop}
                onClick={() => inputRef.current?.click()}
                role="button"
                tabIndex={0}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        inputRef.current?.click();
                    }
                }}
            >
                <input
                    ref={inputRef}
                    type="file"
                    accept=".csv,text/csv"
                    onChange={handleFileChange}
                    disabled={isUploading}
                    hidden
                />
                {selectedFile ? (
                    <div className="dropzone__selected">
                        <strong>{selectedFile.name}</strong>
                        <span>{formatSize(selectedFile.size)}</span>
                    </div>
                ) : (
                    <div className="dropzone__placeholder">
                        <strong>Choose a SIS enrolment CSV</strong>
                        <span>or drag and drop here (supports large exports up to 64 MB)</span>
                    </div>
                )}
            </div>

            <div className="upload-actions">
                <button
                    type="submit"
                    className="btn btn--primary"
                    disabled={selectedFile === null || isUploading}
                >
                    {isUploading ? 'Parsing & Building Diff Preview…' : 'Upload & Preview Diff'}
                </button>
            </div>
        </form>
    );
}
