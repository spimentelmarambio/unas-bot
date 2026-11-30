// Compila los assets del panel (React vía wp.element) y del widget público (Preact).
//   node build.mjs          → build de producción (minificado)
//   node build.mjs --watch  → recompila al guardar
import * as esbuild from 'esbuild';
import { rmSync, mkdirSync } from 'node:fs';

const watch = process.argv.includes('--watch');
const dev = watch || process.argv.includes('--dev');
const common = {
  bundle: true,
  minify: !dev,
  sourcemap: dev ? 'inline' : false,
  target: ['es2019', 'chrome88', 'safari14', 'firefox88'],
  legalComments: 'none',
  logLevel: 'info',
  loader: { '.css': 'css', '.svg': 'text' },
  // Aísla el build de cualquier tsconfig.json de carpetas superiores (el repo contiene una app Next.js).
  tsconfigRaw: '{}',
};

mkdirSync('assets/build', { recursive: true });

const admin = {
  ...common,
  entryPoints: { admin: 'assets/src/admin/index.jsx' },
  outdir: 'assets/build',
  format: 'iife',
  // El panel usa el React que WordPress ya carga (wp.element): nada de React duplicado.
  jsx: 'transform',
  jsxFactory: 'h',
  jsxFragment: 'Fragment',
  inject: ['assets/src/admin/lib/jsx-shim.js'],
};

const pub = {
  ...common,
  entryPoints: { public: 'assets/src/public/index.jsx' },
  outdir: 'assets/build',
  format: 'iife',
  jsx: 'automatic',
  jsxImportSource: 'preact',
};

if (watch) {
  for (const cfg of [admin, pub]) {
    const ctx = await esbuild.context(cfg);
    await ctx.watch();
  }
  console.log('Observando cambios…');
} else {
  await Promise.all([esbuild.build(admin), esbuild.build(pub)]);
}
