<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <meta name="referrer" content="no-referrer">

    <title>Confirmação de e-mail | CiViTas</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #f5f3ff;
            font-family: Arial, sans-serif;
            color: #1f2937;
        }

        .card {
            width: 100%;
            max-width: 460px;
            padding: 40px 32px;
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.06);
            text-align: center;
        }

        .brand {
            color: #7c3aed;
            font-size: 28px;
            font-weight: bold;
            margin-bottom: 32px;
        }

        h1 {
            font-size: 24px;
            margin-bottom: 16px;
        }

        p {
            color: #6b7280;
            font-size: 15px;
            line-height: 1.6;
        }

        .button {
            display: block;
            width: 100%;
            margin-top: 28px;
            padding: 14px 20px;
            border: none;
            border-radius: 8px;
            background: #7c3aed;
            color: #ffffff;
            font-size: 15px;
            font-weight: bold;
            text-decoration: none;
            cursor: pointer;
        }

        .button:hover {
            background: #6d28d9;
        }

        .footer {
            margin-top: 28px;
            font-size: 12px;
            color: #9ca3af;
        }
    </style>
</head>

<body>

    <main class="card">

        <div class="brand">CiViTas</div>

        @if ($alreadyVerified)

            <h1>E-mail já confirmado</h1>

            <p>
                Seu endereço de e-mail já foi confirmado.
                Você pode acessar sua conta normalmente.
            </p>

            <a
                class="button"
                href="{{ rtrim(config('app.frontend_url'), '/') }}/login"
            >
                Ir para o login
            </a>

        @else

            <h1>Confirme seu e-mail</h1>

            <p>
                Para concluir seu cadastro no CiViTas,
                confirme seu endereço de e-mail
                utilizando o botão abaixo.
            </p>

            <form method="POST" action="{{ $verificationUrl }}">

                @csrf

                <button class="button" type="submit">
                    Confirmar meu e-mail
                </button>

            </form>

        @endif

        <div class="footer">
            CiViTas — Gestão de equipes e projetos
        </div>

    </main>

</body>

</html>