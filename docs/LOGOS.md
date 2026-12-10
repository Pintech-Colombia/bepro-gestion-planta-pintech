# Logos e imágenes de marca

Inventario de las imágenes de `public/`, dónde se usa cada una y qué falta. El nombre del sistema, la razón social y la
marca de producto («BePro Coatings») salen de `config/app.php` y `config/company.php`, nunca de una imagen.

Los logos de Pintech los entregó la diseñadora (40º Publicidad, 2026-04-13/14): el logo completo («LINEAS 2026», SVG y
PNG), la flor sola («FLOR», SVG y JPG) y la identidad cromática (PDF). El manual de marca completo, la variante para
fondo oscuro y la tipografía siguen pendientes. Los logos de BePro no vienen de esa entrega.

## Inventario

| Archivo                         | Medidas               | Dónde se usa                                                                         |
| ------------------------------- | --------------------- | ------------------------------------------------------------------------------------ |
| `images/logo-pintech.png`       | 600×331, transparente | Sidebar en el celular, pantallas de acceso, página de error, correos, Excel de la OP |
| `images/logo-icon.svg`          | la flor               | Sidebar (`app-logo.tsx`, `app-logo-icon.tsx`) e ícono SVG de la pestaña              |
| `favicon.ico`                   | 32×32, la flor        | Ícono de la pestaña                                                                  |
| `apple-touch-icon.png`          | 6640×3664             | Ícono al agregar el sistema a la pantalla de inicio del iPhone                       |
| `images/logo-pintech-pdf.png`   | 420×232, opaco        | PDF de OP, I+D y pie de la cotización                                                |
| `images/logo-bepro-pdf.png`     | 420×417, opaco        | Encabezado del PDF de la cotización                                                  |
| `images/logo-bepro-calidad.png` | 184×204, opaco        | Certificado de calidad (PDF)                                                         |
| `images/beprologoqr.png`        | 410×500               | Logo en el centro del código QR (`QrImageService`)                                   |
| `images/beprocoatings.png`      | 1604×1592             | Página pública del QR (`Public/QrLanding`)                                           |
| `images/side-login.webp`        | 1000×1333, 83 KB      | Foto del login y de «¿Olvidaste tu contraseña?»                                      |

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

## Foto del login

`side-login.webp` se generó con Gemini (IA) el 2026-12-10: no lleva crédito. Antes había una foto de Magnific con
licencia gratuita, que exige mostrar «Designed by Magnific» con enlace; se cambió para no llevarlo. Una foto nueva se
reduce antes de subirla (Squoosh: ancho 1000, WebP calidad 75) y nunca se toma de un buscador sin revisar su licencia.

## Pendiente

- **SVG falsos:** `logo-icon.svg` (123 KB) guarda la flor como una imagen PNG dentro del SVG, porque CorelDRAW exporta
  así lo que tiene transparencia. Se reemplaza cuando la diseñadora envíe la flor con los pétalos en vector.
- **`apple-touch-icon.png`:** Apple espera un cuadrado de 180×180 con fondo sólido. Hacerlo con la flor sobre blanco.
- **`beprocoatings.png`:** se muestra a 80 px en la página del QR (la abren clientes con datos móviles). Recortar el
  margen blanco y reducirlo.
- Pedir a la diseñadora: flor y logo en vector real, variante para fondo oscuro, confirmar la flor como favicon y el
  manual de marca.
