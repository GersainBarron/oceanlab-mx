/// <reference types="astro/client" />
interface ImportMetaEnv {
  /** «demo» (datos sintéticos, por omisión) o «api» (backend PHP real). */
  readonly PUBLIC_OCEANLAB_MODE?: 'demo' | 'api';
  /** Opcional: URL completa de index.php de la API si no está en la misma base. */
  readonly PUBLIC_OCEANLAB_API?: string;
}
interface ImportMeta { readonly env: ImportMetaEnv }
