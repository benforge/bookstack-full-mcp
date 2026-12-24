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
