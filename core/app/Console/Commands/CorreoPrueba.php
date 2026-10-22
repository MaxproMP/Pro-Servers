<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\PaymentReceiptMail;
use App\Mail\RecoveryMail;
use App\Mail\SecurityAlertMail;
use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeMail;
use App\Support\CorreoFormato as F;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

final class CorreoPrueba extends Command
{
    protected $signature = 'correo:prueba {--to= : Destinatario (por defecto MAIL_PRUEBA_TO)} {--assets-url= : URL base alternativa para las imágenes (p. ej. un túnel temporal)} {--incrustar : Incrusta las imágenes de public/email-assets (para probar antes de publicarlas)}';

    protected $description = 'Envía una muestra de cada plantilla de correo con datos de prueba';

    public function handle(): int
    {
        $to = (string) ($this->option('to') ?: env('MAIL_PRUEBA_TO', ''));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error('Indicá el destinatario con --to= o MAIL_PRUEBA_TO.');

            return self::FAILURE;
        }

        $f = F::fecha();
        $ip = F::ip('190.12.45.67');
        $ua = F::dispositivo('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0 Safari/537.36');
        $enlace = 'https://www.professional-servers.com.ar/index.html#PRUEBA-sin-enlace-real';

        $lista = [
            '1 Verificación de correo' => new VerifyEmailMail('Máximo', $enlace, $f, $ip, $ua),
            '2 Bienvenida' => new WelcomeMail('Máximo', 'Oro'),
            '3 Recuperación de contraseña' => ['emails.reset-password', ['enlace' => $enlace, 'nombre' => 'Máximo', 'fecha' => $f, 'ip' => $ip, 'dispositivo' => $ua, 'expira' => 60], 'Recuperación de cuenta / cambio de contraseña'],
            '4 Restablecimiento por soporte' => new RecoveryMail('maxpro', 'full_recovery', 'https://www.professional-servers.com.ar/index.html', $enlace),
            '5 Comprobante de pago' => new PaymentReceiptMail('Máximo', '#PS-000123', $f, 'Tarjeta', 'Plan Oro', '$15.00 USD', '4242', '1 mes', ['Hasta 50 jugadores', '32 GB de RAM', '4 vCPU', '80 GB de disco', 'Soporte completo para mods (CurseForge y Modrinth)']),
            '6 Aviso de seguridad' => new SecurityAlertMail('Máximo', 'nuevo_dispositivo', $f, $ip, $ua),
        ];

        foreach ($lista as $nombre => $m) {
            [$html, $asunto] = is_array($m)
                ? [view($m[0], $m[1])->render(), $m[2]]
                : [$m->render(), $m->envelope()->subject];
            if ($base = $this->option('assets-url')) {
                $html = str_replace('https://www.professional-servers.com.ar/email-assets', rtrim((string) $base, '/'), $html);
            }
            $imagenes = $this->option('incrustar') ? glob(public_path('email-assets/*.{png,jpg}'), GLOB_BRACE) : [];
            foreach ($imagenes as $ruta) {
                $html = str_replace('https://www.professional-servers.com.ar/email-assets/'.basename($ruta), 'cid:'.basename($ruta), $html);
            }
            Mail::send([], [], function ($msg) use ($to, $html, $asunto, $nombre, $imagenes) {
                $msg->to($to)->subject("[PRUEBA $nombre] $asunto")->html($html)
                    ->replyTo((string) config('mail.reply_to.address'), (string) config('mail.reply_to.name'));
                foreach ($imagenes as $ruta) {
                    $msg->getSymfonyMessage()->embedFromPath($ruta, basename($ruta));
                }
            });
            $this->line("enviado a $to: $nombre");
        }

        return self::SUCCESS;
    }
}
