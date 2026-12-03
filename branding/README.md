# Logo

`logo.svg` is the single source: a clock face with the time still available as the green arc.
`build.sh` makes `logo-256.png`, `logo.ico` (16-256 px, for the Windows executables and the installer)
and the two WiX dialog images `banner.bmp` and `dialog.bmp`. The server serves a copy of the SVG at
`server/public/assets/logo.svg` (keep them equal).

    docker run --rm -v "$PWD:/w" -w /w alpine sh -c "apk add -q imagemagick rsvg-convert && sh branding/build.sh"
