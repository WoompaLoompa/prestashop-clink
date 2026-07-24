import { build, context } from 'esbuild';
import { argv } from 'process';

const watch = argv.includes('--watch');

const commonOptions = {
  bundle: true,
  format: 'esm',
  platform: 'browser',
  target: ['es2020'],
  minify: !watch,
  sourcemap: watch,
};

const checkoutBuild = {
  ...commonOptions,
  entryPoints: ['assets/js/clink-checkout.js'],
  outfile: 'assets/js/clink-checkout.min.js',
};

if (watch) {
  const ctx = await context(checkoutBuild);
  await ctx.watch();
  console.log('Watching for changes...');
} else {
  await build(checkoutBuild);
  console.log('Build complete: assets/js/clink-checkout.min.js');
}
