@if (session('status'))
    <div class="alert alert-ok mb-5" role="status">{{ session('status') }}</div>
@endif
@if (session('error'))
    <div class="alert alert-bad mb-5" role="alert">{{ session('error') }}</div>
@endif
@if ($errors->any() && ! $errors->has('email'))
    <div class="alert alert-bad mb-5" role="alert">
        <p class="font-semibold">Please check the form.</p>
        <ul class="mt-1 list-disc pl-5 text-sm">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif
