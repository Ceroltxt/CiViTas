<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirmação de e-mail — CiViTas</title>
</head>

<body style="margin: 0; padding: 0; background-color: #f8fafc; font-family: Arial, sans-serif; color: #1e293b;">

    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding: 40px 15px;">
        <tr>
            <td align="center">

                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width: 580px; background-color: #ffffff; border-radius: 12px; overflow: hidden; border: 1px solid #e2e8f0;">

                    <tr>
                        <td style="background-color: #4f46e5; padding: 32px 30px; text-align: center;">
                            <h1 style="color: #ffffff; margin: 0; font-size: 26px;">
                                CiViTas
                            </h1>

                            <p style="color: #e0e7ff; margin: 6px 0 0; font-size: 14px;">
                                Gestão Integrada e Colaborativa
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding: 36px 32px 28px;">

                            <h2 style="margin: 0 0 16px; font-size: 20px;">
                                Olá, {{ $nome }}!
                            </h2>

                            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                                Seja bem-vindo ao <strong>CiViTas!</strong>
                                Seu cadastro foi realizado com sucesso.
                            </p>

                            <p style="font-size: 15px; line-height: 1.6; color: #475569;">
                                Para ativar sua conta e acessar nossa plataforma,
                                confirme seu endereço de e-mail clicando no botão abaixo.
                            </p>

                            <div style="text-align: center; margin: 30px 0;">
                                <a href="{{ $verificationUrl }}"
                                   style="display: inline-block; background-color: #4f46e5; color: #ffffff; text-decoration: none; font-size: 15px; font-weight: 600; padding: 14px 28px; border-radius: 8px;">
                                    Confirmar meu e-mail
                                </a>
                            </div>

                            <p style="font-size: 14px; line-height: 1.6; color: #64748b;">
                                Este link é válido por {{ $expiresInMinutes }} minutos.
                                Após confirmar seu e-mail, você poderá realizar o login normalmente.
                            </p>

                            <p style="font-size: 13px; color: #64748b;">
                                Caso o botão não funcione, copie e cole o endereço abaixo no navegador:
                            </p>

                            <p style="font-size: 12px; color: #4f46e5; word-break: break-all;">
                                {{ $verificationUrl }}
                            </p>

                            <p style="margin-top: 24px; font-size: 13px; color: #94a3b8;">
                                Se você não realizou este cadastro, ignore este e-mail.
                            </p>

                        </td>
                    </tr>

                    <tr>
                        <td style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px; text-align: center;">
                            <p style="margin: 0; font-size: 12px; color: #94a3b8;">
                                © {{ date('Y') }} CiViTas. Todos os direitos reservados.
                            </p>
                        </td>
                    </tr>

                </table>

            </td>
        </tr>
    </table>

</body>
</html>