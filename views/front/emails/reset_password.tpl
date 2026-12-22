{extends file="emails/layout.tpl"}

{block name="email_content"}
    <table width="100%" border="0" cellspacing="0" cellpadding="0">
        <tr>
            <td style="padding: 20px; font-family: sans-serif; font-size: 16px; line-height: 24px; color: #333333;">
                <h2 style="margin-top: 0; color: {$main_color|default:'#0d6efd'};">
                    Réinitialisation de votre mot de passe
                </h2>

                <p>Bonjour {$user.firstname|default:''|escape},</p>

                <p>
                    Vous avez demandé la réinitialisation du mot de passe associé à votre compte
                    (<strong>{$user.email|default:''|escape}</strong>).
                </p>

                <p style="margin: 28px 0; text-align: center;">
                    <a href="{$reset_link|escape}"
                       style="display: inline-block; padding: 12px 24px; background-color: {$main_color|default:'#0d6efd'}; color: #ffffff; text-decoration: none; font-weight: bold; border-radius: 6px;">
                        Définir un nouveau mot de passe
                    </a>
                </p>

                <p style="font-size: 14px; color: #666666;">
                    Ce lien est valable pendant <strong>1 heure</strong>. Si le bouton ne fonctionne pas, copiez et collez l'adresse suivante dans votre navigateur :
                </p>
                <p style="font-size: 13px; word-break: break-all; background: #f8f9fa; padding: 12px; border-left: 4px solid #dddddd;">
                    <a href="{$reset_link|escape}" style="color: {$main_color\vert{}default:'#0d6efd'};">{$reset_link|escape}</a>
                </p>

                <hr style="border: none; border-top: 1px solid #EEEEEE; margin: 20px 0;">

                <p style="font-size: 13px; color: #777777; margin-bottom: 0;">
                    Si vous n'êtes pas à l'origine de cette demande, vous pouvez ignorer cet e-mail en toute sécurité : votre mot de passe actuel reste inchangé.
                </p>
            </td>
        </tr>
    </table>
{/block}
