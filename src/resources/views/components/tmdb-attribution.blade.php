{{-- The logo and the wording are required by TMDB's API terms (section 3), so don't
     rephrase or recolour them: https://www.themoviedb.org/api-terms-of-use
     The logo has to stay less prominent than our own. It is TMDB's own file, from
     https://www.themoviedb.org/about/logos-attribution --}}
<div {{ $attributes }}>
    <a href="https://www.themoviedb.org/" rel="noopener" class="inline-block">
        <img src="{{ asset('brand/tmdb.svg') }}" alt="TMDB" width="92" height="12" loading="lazy" class="h-3 w-auto">
    </a>
    <p class="mt-1">
        This website uses <a href="https://www.themoviedb.org/" rel="noopener" class="underline hover:no-underline">TMDB</a> and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.
    </p>
</div>
