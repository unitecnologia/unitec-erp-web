<div class="erp-home-logo">
    <span class="erp-home-logo__geo erp-home-logo__geo--tr" aria-hidden="true"></span>
    <span class="erp-home-logo__geo erp-home-logo__geo--bl" aria-hidden="true"></span>
    <img
        src="{{ asset('img/erp/brand/unitecnologia-logo.png') }}"
        alt="Unitecnologia Sistemas"
        decoding="async"
        class="erp-home-logo__img"
    >
</div>
<style>
.fi-body:has(.erp-home-page){display:flex;flex-direction:column;height:100dvh;max-height:100dvh;overflow:hidden}
.fi-body:has(.erp-home-page) .fi-layout{display:flex;flex-direction:column;flex:1;min-height:0;overflow:hidden}
.fi-body:has(.erp-home-page) .fi-main-ctn,.fi-body:has(.erp-home-page) .fi-main{display:flex;flex-direction:column;flex:1;min-height:0;overflow:hidden}
.fi-body:has(.erp-home-page) .fi-main{padding:0 !important;background:#d7e1ea !important}
.erp-home-page.fi-page,.erp-home-page .fi-page-header-main-ctn,.erp-home-page .fi-page-main,.erp-home-page .fi-page-content,.erp-home-page .fi-sc,.erp-home-page .fi-sc>*,.erp-home-page .fi-sc-component{display:flex !important;flex-direction:column;flex:1;min-height:0;height:100%;padding:0 !important;gap:0 !important;background:transparent !important;border:0 !important;box-shadow:none !important;overflow:hidden}
.erp-home-page .fi-header,.erp-home-page .fi-page-header-main-ctn>.fi-page-header{display:none !important}

.erp-home-logo{
    position:relative;
    isolation:isolate;
    display:flex;
    flex:1 1 auto;
    align-items:center;
    justify-content:center;
    width:100%;
    height:100%;
    min-height:0;
    overflow:hidden;
    padding:clamp(1.25rem,4vw,2.75rem);
    background:
        radial-gradient(ellipse 70% 55% at 50% 46%, rgba(255,255,255,.92) 0%, rgba(255,255,255,.35) 46%, transparent 72%),
        linear-gradient(158deg, #c9d5e2 0%, #d7e1ea 24%, #e7eef4 52%, #f4f7fa 76%, #ffffff 100%);
}

.erp-home-logo::before,
.erp-home-logo::after{
    content:"";
    position:absolute;
    pointer-events:none;
    z-index:0;
}

/* Canto superior esquerdo: círculo + losango discreto */
.erp-home-logo::before{
    top:-7.5rem;
    left:-6.5rem;
    width:18rem;
    height:18rem;
    border-radius:50%;
    background:rgba(92,118,146,.13);
    box-shadow:
        7.4rem 6.2rem 0 -5.6rem rgba(92,118,146,.16),
        4.6rem 8.4rem 0 -6.4rem rgba(255,255,255,.55);
}

/* Canto inferior direito: círculo amplo */
.erp-home-logo::after{
    right:-8rem;
    bottom:-8.5rem;
    width:20rem;
    height:20rem;
    border-radius:50%;
    background:rgba(92,118,146,.11);
    box-shadow:
        -6.8rem -5.4rem 0 -6.2rem rgba(92,118,146,.14),
        -11.2rem -2.2rem 0 -7rem rgba(255,255,255,.5);
}

.erp-home-logo__geo{
    position:absolute;
    pointer-events:none;
    z-index:0;
}

/* Canto superior direito: quadrado arredondado rotacionado */
.erp-home-logo__geo--tr{
    top:2.6rem;
    right:3.4rem;
    width:6.8rem;
    height:6.8rem;
    border:1.35rem solid rgba(92,118,146,.10);
    border-radius:1.15rem;
    transform:rotate(28deg);
}

/* Canto inferior esquerdo: anel discreto */
.erp-home-logo__geo--bl{
    left:3.2rem;
    bottom:2.6rem;
    width:8.6rem;
    height:8.6rem;
    border-radius:50%;
    border:1.45rem solid rgba(92,118,146,.09);
}

.erp-home-logo__img{
    position:relative;
    z-index:1;
    display:block;
    width:auto;
    height:auto;
    max-width:min(53.2rem,90%);
    max-height:min(23.1rem,64%);
    object-fit:contain;
    object-position:center;
}

@media (max-width:720px){
    .erp-home-logo::before{width:13rem;height:13rem;top:-5.5rem;left:-4.8rem}
    .erp-home-logo::after{width:14.5rem;height:14.5rem;right:-5.8rem;bottom:-6.2rem}
    .erp-home-logo__geo--tr{width:4.6rem;height:4.6rem;top:1.4rem;right:1.4rem;border-width:.95rem}
    .erp-home-logo__geo--bl{width:5.8rem;height:5.8rem;left:1.3rem;bottom:1.4rem;border-width:1rem}
    .erp-home-logo__img{max-width:min(39.2rem,92%);max-height:min(16.8rem,59%)}
}
</style>
