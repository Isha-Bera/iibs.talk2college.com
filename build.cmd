@echo off
REM Rebuilds the minified CSS/JS used by the page. Run after editing assets\style.css or assets\main.js
REM Requires Node.js. Usage: double-click, or run  build.cmd
call npx --yes esbuild assets/style.css --minify --outfile=assets/style.min.css
call npx --yes esbuild assets/main.js --minify --outfile=assets/main.min.js
echo Done. Remember to bump ?v= in index.html if you want browsers to reload the new files.
