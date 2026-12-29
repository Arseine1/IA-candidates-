<?php
// Port de src/image-pdf.js : convertit une photo/scan (JPEG/PNG) en PDF A4 (paysage auto-tourné).
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

const EXTENSIONS_IMAGE = ['.jpg', '.jpeg', '.png'];

function typeImage(string $buf): ?string
{
    if (strlen($buf) > 3 && substr($buf, 0, 3) === "\xff\xd8\xff") return 'jpeg';
    if (strlen($buf) > 8 && substr($buf, 0, 8) === "\x89PNG\x0d\x0a\x1a\x0a") return 'png';
    return null;
}

function imageEnPdf(string $buf): string
{
    $type = typeImage($buf);
    if (!$type) throw new Exception("Image non reconnue.");
    $img = @imagecreatefromstring($buf);
    if (!$img) throw new Exception("Image illisible.");
    $largeurImg = imagesx($img);
    $hauteurImg = imagesy($img);

    $pdf = new TCPDF('P', 'pt', 'A4', true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->AddPage();
    $pageLargeur = $pdf->getPageWidth() - 56;
    $pageHauteur = $pdf->getPageHeight() - 56;

    $tmp = tempnam(sys_get_temp_dir(), 'img') . '.' . ($type === 'jpeg' ? 'jpg' : 'png');
    if ($type === 'jpeg') imagejpeg($img, $tmp, 90); else imagepng($img, $tmp);

    if ($largeurImg > $hauteurImg * 1.15) {
        // Image en paysage : on tourne la page elle-même pour remplir au mieux.
        $pdf->setPage(1);
        $pdf->deletePage(1);
        $pdf->AddPage('L', 'A4');
        $pageLargeur = $pdf->getPageWidth() - 56;
        $pageHauteur = $pdf->getPageHeight() - 56;
    }
    $echelle = min($pageLargeur / $largeurImg, $pageHauteur / $hauteurImg);
    $w = $largeurImg * $echelle;
    $h = $hauteurImg * $echelle;
    $x = ($pdf->getPageWidth() - $w) / 2;
    $y = ($pdf->getPageHeight() - $h) / 2;
    $pdf->Image($tmp, $x, $y, $w, $h, '', '', '', false, 300);

    @unlink($tmp);
    imagedestroy($img);
    return $pdf->Output('', 'S');
}
