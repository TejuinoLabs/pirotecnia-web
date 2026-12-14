export const cameraMessage = error => ({
    DecoderLoadError: 'No se pudo cargar el lector local. Revisa la conexión o compatibilidad del navegador; puedes escribir el código manualmente.',
    NotAllowedError: 'No se pudo acceder a la cámara. Autoriza su uso en el navegador o escribe el código manualmente.',
    SecurityError: 'No se pudo acceder a la cámara. Revisa los permisos del navegador.',
    NotFoundError: 'No se encontró una cámara. Puedes escribir el código manualmente.',
    NotReadableError: 'La cámara está ocupada por otra aplicación. Ciérrala e intenta nuevamente.',
    OverconstrainedError: 'La cámara seleccionada no está disponible. Elige otra cámara.',
}[error?.name] || 'No se pudo acceder a la cámara. Intenta nuevamente o escribe el código manualmente.');
