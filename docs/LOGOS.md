# Logos e imágenes de marca

Inventario de las imágenes de `public/`, dónde se usa cada una y qué falta. El nombre del sistema, la razón social y la
marca de producto («BePro Coatings») salen de `config/app.php` y `config/company.php`, nunca de una imagen.

Los logos de Pintech los entregó la diseñadora (40º Publicidad, 2026-04-13/14): el logo completo («LINEAS 2026», SVG y
PNG), la flor sola («FLOR», SVG y JPG) y la identidad cromática (PDF). El manual de marca completo y la tipografía
siguen pendientes. La variante para fondo oscuro (`logo-pintech-on-dark.png`) es la de la página web de la empresa
(`pintech.com.co`, `logo_pintech_b.png`, 2020). Los logos de BePro no vienen de esa entrega.

## Inventario

| Archivo                           | Medidas                 | Dónde se usa                                                                          |
| --------------------------------- | ----------------------- | ------------------------------------------------------------------------------------- |
| `images/logo-pintech.png`         | 515×234, sin margen     | Modo claro (`<BrandLogo>`): barra del celular, acceso, error; correos, Excel de la OP |
| `images/logo-pintech-on-dark.png` | 551×250, letras blancas | Sidebar abierto (`app-logo.tsx`) y modo oscuro (`<BrandLogo>`)                        |
| `images/logo-icon.svg`            | la flor, vector, 3 KB   | Sidebar plegado (`app-logo.tsx`) e ícono SVG de la pestaña                            |
| `favicon.ico`                     | 32×32, la flor          | Ícono de la pestaña                                                                   |
| `apple-touch-icon.png`            | 180×180, fondo blanco   | Ícono al agregar el sistema a la pantalla de inicio del iPhone                        |
| `images/logo-pintech-pdf.png`     | 420×232, opaco          | PDF de OP, I+D y pie de la cotización                                                 |
| `images/logo-bepro-pdf.png`       | 420×417, opaco          | Encabezado del PDF de la cotización                                                   |
| `images/logo-bepro-calidad.png`   | 184×204, opaco          | Certificado de calidad (PDF)                                                          |
| `images/beprologoqr.png`          | 410×500                 | Logo en el centro del código QR (`QrImageService`)                                    |
| `images/beprocoatings.png`        | 203×240, sin margen     | Página pública del QR (`Public/QrLanding`)                                            |
| `images/side-login.webp`          | 1000×1333, 83 KB        | Foto del login y de «¿Olvidaste tu contraseña?»                                       |

Las imágenes de los PDF se incrustan con `App\Support\ImageDataUri` (una sola pieza para todos los PDF). Las copias
`-pdf` son opacas a propósito: DomPDF gasta mucha memoria con PNG transparentes.

## Paleta (identidad cromática de la diseñadora)

| Color                    | RGB           | Hex       |
| ------------------------ | ------------- | --------- |
| Azul cielo               | 113, 208, 246 | `#71D0F6` |
| Verde                    | 103, 189, 0   | `#67BD00` |
| Amarillo                 | 255, 242, 18  | `#FFF212` |
| Naranja claro            | 253, 185, 46  | `#FDB92E` |
| Naranja                  | 241, 97, 54   | `#F16136` |
| Violeta                  | 139, 133, 191 | `#8B85BF` |
| Gris del texto «Pintech» | 55, 52, 53    | `#373435` |
| Gris del eslogan         | 132, 134, 136 | `#848688` |

Los colores de la interfaz del ERP no salen de aquí: son los tokens de `resources/css/app.css` (`DESIGN.md`).

## La flor en vector

`logo-icon.svg` se armó a mano el 2026-12-10: 6 elipses (los pétalos) medidas sobre la flor de la diseñadora, y los
cruces pintados con los colores de su imagen (la gota oscura del centro es el cruce del pétalo verde con el naranja).
Reemplazó un SVG de CorelDRAW que guardaba la flor como PNG dentro (123 KB). Si la diseñadora entrega el vector
oficial, se cambia por ese. Al cambiarla, subir el `?v=` de `app-logo.tsx` y `app.blade.php`.

## Foto del login

`side-login.webp` se generó con Gemini (IA) el 2026-12-10: no lleva crédito. Antes había una foto de Magnific con
licencia gratuita, que exige mostrar «Designed by Magnific» con enlace; se cambió para no llevarlo. Una foto nueva se
reduce antes de subirla (Squoosh: ancho 1000, WebP calidad 75) y nunca se toma de un buscador sin revisar su licencia.

## Pendiente

- Si algún día llegan de la diseñadora: logo en vector real y manual de marca.
