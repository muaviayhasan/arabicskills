# Fonts

`NotoSansArabic-Regular.ttf` and `NotoSansArabic-Bold.ttf` draw the Arabic on the A4 QR card print sheets
(`App\Support\QrCardSheet`). They are embedded in a sheet's PDF only when its text has Arabic in it.

They are Noto Sans Arabic, from https://notofonts.github.io/arabic/ (unhinted TTF), under the SIL Open Font
License 1.1 in `OFL.txt`. They are cut down to the Arabic block and the presentation forms of its letters, without
the OpenType layout tables, which a PDF does not use, with fontTools:

```
pyftsubset NotoSansArabic-Regular.ttf --unicodes="U+0020,U+00A0,U+0600-06FF,U+FB50-FBFF,U+FE70-FEFF" \
    --layout-features='' --drop-tables+=GDEF,GSUB,GPOS --no-hinting --output-file=NotoSansArabic-Regular.ttf
```

and the same for the bold.
