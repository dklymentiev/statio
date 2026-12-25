<?php /** The theme, the font and the colours of every page: the admin, the landing, the login. "mesh" is the old name of dark. */ ?>
<script>(function () { var t; try { t = localStorage.getItem('statio-theme') } catch (e) {} document.documentElement.dataset.theme = t === 'mesh' ? 'dark' : t || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') })()</script>
<link rel="preload" href="/dashboard/app/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/dashboard/app/fonts/inter.css">
<link rel="stylesheet" href="/dashboard/app/kit/tokens.css">
