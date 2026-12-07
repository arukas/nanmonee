@if (session('status'))
    <div class="feedback feedback-success" role="status">{{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="feedback feedback-error" role="alert">
        <strong>请检查填写内容</strong>
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
