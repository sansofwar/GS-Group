# Gera icon.png (256x256) e icon.ico (multi-resolucao: 16, 32, 48, 64, 128, 256) com anti-aliasing GDI+
# Uso: powershell -ExecutionPolicy Bypass -File desktop\gerar_icone.ps1

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing

$desktopDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$pngPath    = Join-Path $desktopDir 'icon.png'
$icoPath    = Join-Path $desktopDir 'icon.ico'

function New-RoundedRectPath {
    param([float]$x, [float]$y, [float]$w, [float]$h, [float]$r)
    $d = $r * 2
    $path = New-Object System.Drawing.Drawing2D.GraphicsPath
    $path.AddArc($x, $y, $d, $d, 180, 90)
    $path.AddArc($x + $w - $d, $y, $d, $d, 270, 90)
    $path.AddArc($x + $w - $d, $y + $h - $d, $d, $d, 0, 90)
    $path.AddArc($x, $y + $h - $d, $d, $d, 90, 90)
    $path.CloseFigure()
    return $path
}

function Render-GsIcon {
    param([int]$size)
    $bmp = New-Object System.Drawing.Bitmap($size, $size, [System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
    $g = [System.Drawing.Graphics]::FromImage($bmp)
    $g.SmoothingMode      = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
    $g.InterpolationMode  = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
    $g.PixelOffsetMode    = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
    $g.TextRenderingHint  = [System.Drawing.Text.TextRenderingHint]::AntiAliasGridFit
    $g.Clear([System.Drawing.Color]::Transparent)

    $pad = [float]([math]::Max(1, $size * 0.04))
    $w   = $size - ($pad * 2)
    $r   = [float]($w * 0.24)
    $rect = New-Object System.Drawing.RectangleF($pad, $pad, $w, $w)
    $path = New-RoundedRectPath -x $pad -y $pad -w $w -h $w -r $r

    # Fundo com degrade indigo -> azul -> ciano
    $p1 = [System.Drawing.PointF]::new($pad, $pad)
    $p2 = [System.Drawing.PointF]::new([float]($pad + $w), [float]($pad + $w))
    $brushBg = [System.Drawing.Drawing2D.LinearGradientBrush]::new(
        $p1,
        $p2,
        [System.Drawing.Color]::FromArgb(255, 79, 70, 229),
        [System.Drawing.Color]::FromArgb(255, 6, 182, 212)
    )
    $blend = New-Object System.Drawing.Drawing2D.ColorBlend
    $blend.Colors = @(
        [System.Drawing.Color]::FromArgb(255, 67, 56, 202),
        [System.Drawing.Color]::FromArgb(255, 79, 70, 229),
        [System.Drawing.Color]::FromArgb(255, 14, 165, 233),
        [System.Drawing.Color]::FromArgb(255, 6, 182, 212)
    )
    $blend.Positions = @(0.0, 0.35, 0.72, 1.0)
    $brushBg.InterpolationColors = $blend
    $g.FillPath($brushBg, $path)

    # Brilho suave no topo esquerdo
    $g.SetClip($path)
    $glossRect = [System.Drawing.RectangleF]::new([float]($pad - $w * 0.15), [float]($pad - $w * 0.25), [float]($w * 1.1), [float]($w * 0.75))
    $gp1 = [System.Drawing.PointF]::new($pad, $pad)
    $gp2 = [System.Drawing.PointF]::new($pad, [float]($pad + $w * 0.55))
    $glossBrush = [System.Drawing.Drawing2D.LinearGradientBrush]::new(
        $gp1,
        $gp2,
        [System.Drawing.Color]::FromArgb(72, 255, 255, 255),
        [System.Drawing.Color]::FromArgb(0, 255, 255, 255)
    )
    $g.FillEllipse($glossBrush, $glossRect)
    $g.ResetClip()

    # Borda interna sutil
    $penWidth = [float]([math]::Max(1.0, $size * 0.02))
    $penBorder = New-Object System.Drawing.Pen([System.Drawing.Color]::FromArgb(85, 255, 255, 255), $penWidth)
    $g.DrawPath($penBorder, $path)

    # Monograma "GS" centralizado com sombra leve
    $fontSize = [float]($size * 0.40)
    $font = New-Object System.Drawing.Font('Segoe UI', $fontSize, [System.Drawing.FontStyle]::Bold, [System.Drawing.GraphicsUnit]::Pixel)
    $sf = New-Object System.Drawing.StringFormat
    $sf.Alignment     = [System.Drawing.StringAlignment]::Center
    $sf.LineAlignment = [System.Drawing.StringAlignment]::Center

    $shadowOffset = [float]([math]::Max(1.0, $size * 0.025))
    $shadowRect = [System.Drawing.RectangleF]::new($pad, [float]($pad + $shadowOffset + ($size * 0.02)), $w, $w)
    $shadowBrush = [System.Drawing.SolidBrush]::new([System.Drawing.Color]::FromArgb(75, 15, 23, 42))
    $g.DrawString('GS', $font, $shadowBrush, $shadowRect, $sf)

    $textRect = [System.Drawing.RectangleF]::new($pad, [float]($pad + ($size * 0.02)), $w, $w)
    $textBrush = [System.Drawing.SolidBrush]::new([System.Drawing.Color]::White)
    $g.DrawString('GS', $font, $textBrush, $textRect, $sf)

    # Detalhe de brilho (estrela 4 pontas no canto superior direito para tamanhos >= 32)
    if ($size -ge 32) {
        $sx = [float]($pad + $w * 0.80)
        $sy = [float]($pad + $w * 0.21)
        $sr = [float]($w * 0.085)
        $si = [float]($sr * 0.30)
        [System.Drawing.PointF[]]$pts = @(
            [System.Drawing.PointF]::new($sx, [float]($sy - $sr)),
            [System.Drawing.PointF]::new([float]($sx + $si), [float]($sy - $si)),
            [System.Drawing.PointF]::new([float]($sx + $sr), $sy),
            [System.Drawing.PointF]::new([float]($sx + $si), [float]($sy + $si)),
            [System.Drawing.PointF]::new($sx, [float]($sy + $sr)),
            [System.Drawing.PointF]::new([float]($sx - $si), [float]($sy + $si)),
            [System.Drawing.PointF]::new([float]($sx - $sr), $sy),
            [System.Drawing.PointF]::new([float]($sx - $si), [float]($sy - $si))
        )
        $starBrush = New-Object System.Drawing.SolidBrush([System.Drawing.Color]::FromArgb(220, 255, 255, 255))
        $g.FillPolygon($starBrush, $pts)
        $starBrush.Dispose()
    }

    $textBrush.Dispose()
    $shadowBrush.Dispose()
    $sf.Dispose()
    $font.Dispose()
    $penBorder.Dispose()
    $glossBrush.Dispose()
    $brushBg.Dispose()
    $path.Dispose()
    $g.Dispose()
    return $bmp
}

# Salva icon.png (256x256)
$bmp256 = Render-GsIcon -size 256
$bmp256.Save($pngPath, [System.Drawing.Imaging.ImageFormat]::Png)
$bmp256.Dispose()

# Gera icon.ico multi-resolucao (PNG-encoded dentro do ICO, padrao Windows Vista+/10/11)
$sizes = @(16, 32, 48, 64, 128, 256)
$imagesBytes = New-Object System.Collections.Generic.List[byte[]]

foreach ($sz in $sizes) {
    $b = Render-GsIcon -size $sz
    $ms = New-Object System.IO.MemoryStream
    $b.Save($ms, [System.Drawing.Imaging.ImageFormat]::Png)
    $imagesBytes.Add($ms.ToArray())
    $ms.Dispose()
    $b.Dispose()
}

$fs = [System.IO.File]::Create($icoPath)
$bw = New-Object System.IO.BinaryWriter($fs)
try {
    # ICONDIR header: reserved(0), type(1=icon), count
    $bw.Write([uint16]0)
    $bw.Write([uint16]1)
    $bw.Write([uint16]$sizes.Count)

    $offset = 6 + (16 * $sizes.Count)
    for ($i = 0; $i -lt $sizes.Count; $i++) {
        $sz = $sizes[$i]
        $dim = if ($sz -ge 256) { [byte]0 } else { [byte]$sz }
        $bytes = $imagesBytes[$i]
        $bw.Write($dim)              # width
        $bw.Write($dim)              # height
        $bw.Write([byte]0)           # color count
        $bw.Write([byte]0)           # reserved
        $bw.Write([uint16]1)         # planes
        $bw.Write([uint16]32)        # bit count
        $bw.Write([uint32]$bytes.Length)
        $bw.Write([uint32]$offset)
        $offset += $bytes.Length
    }
    foreach ($bytes in $imagesBytes) {
        $bw.Write($bytes)
    }
} finally {
    $bw.Dispose()
    $fs.Dispose()
}

Write-Host "Icones gerados com sucesso:"
Write-Host " - $pngPath ($([math]::Round((Get-Item $pngPath).Length / 1KB, 1)) KB)"
Write-Host " - $icoPath ($([math]::Round((Get-Item $icoPath).Length / 1KB, 1)) KB)"
