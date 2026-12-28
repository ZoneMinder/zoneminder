# Font Face Observer 2.3.0 source

`../fontfaceobserver.standalone.js` is compiled from these files. All of them
are unchanged from upstream. `dom.js` is from
[closure-dom](https://github.com/bramstein/closure-dom) 0.2.6, the version that
Font Face Observer 2.3.0 is built with. The rest are from
[fontfaceobserver](https://github.com/bramstein/fontfaceobserver).

To rebuild it, run this here with
[Closure Compiler](https://github.com/google/closure-compiler) v20220502:

```sh
echo '/** @provideGoog */ var goog = {};' > /tmp/goog.js
java -jar compiler.jar -O ADVANCED --language_in ECMASCRIPT5_STRICT \
  --output_wrapper '(function(){%output%}());' \
  /tmp/goog.js dom.js descriptors.js ruler.js observer.js exports.js
```

The output is the same as the shipped file, byte for byte, apart from the banner
comment at the start of the shipped file.
