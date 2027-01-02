<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width">
    <title>Authorize {{ $clientName }}</title>
</head>
<body>
<main>
    <h1>Authorize {{ $clientName }}</h1>
    <p>Client: <code>{{ $clientId }}</code></p>
    <p>You are signed in to BookStack as {{ $userName }}. The client will act with your BookStack rights. It asks for:</p>
    <ul>
        @foreach ($scopes as $scope => $description)
            <li><code>{{ $scope }}</code>: {{ $description }}</li>
        @endforeach
    </ul>

    <p id="redirect-site">After you approve, BookStack sends you to this site: <strong>{{ $redirectHost }}</strong></p>
    @if ($localRedirect)
        <p id="local-redirect-warning">Warning: this site is an application on this computer. Approve only if you started this connection from an application on this computer a short time ago.</p>
    @endif

    <form method="POST" action="{{ $action }}" data-decision="approve">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        @foreach ($approve as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit">Approve</button>
    </form>

    <form method="POST" action="{{ $action }}" data-decision="deny">
        <input type="hidden" name="_token" value="{{ csrf_token() }}">
        @foreach ($deny as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button type="submit">Deny</button>
    </form>
</main>
</body>
</html>
