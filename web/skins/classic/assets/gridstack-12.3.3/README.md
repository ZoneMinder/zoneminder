# GridStack 12.3.3

`dist/gridstack-all.js` is compiled from the TypeScript files in `src/`, which
are from [upstream](https://github.com/gridstack/gridstack.js/tree/v12.3.3) and
unchanged except for line endings.
`dist/gridstack.css` is compiled from `dist/src/gridstack.scss`.

`webpack.config.js` is upstream's. `tsconfig.json` is too, without the `types`
line that only upstream's tests need.

To rebuild `gridstack-all.js`, run this in a copy of this directory. The
versions are the ones in upstream's `yarn.lock`.

```sh
npm install --no-save webpack@5.94.0 webpack-cli@5.0.1 ts-loader@9.4.2 \
  typescript@5.0.4 terser@5.31.6 terser-webpack-plugin@5.3.10
npx webpack
```

The output is the same as the shipped file, byte for byte.
