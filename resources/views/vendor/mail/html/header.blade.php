{{--
    Encabezado de los correos: el logo de Pintech, con el nombre del sistema como texto alternativo.
    Guía de marca: /docs/LOGOS.md
--}}
@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') . '/images/logo-pintech.png' }}" class="logo" alt="{{ config('app.name') }}" style="height:64px;width:auto;object-fit:contain;">
</a>
</td>
</tr>
