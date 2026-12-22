param(
    [Parameter(Mandatory=$true)]
    [string]$ImgPath
)

$ErrorActionPreference = 'Stop'
$out = [ordered]@{
    valid = $false
    width = 0
    height = 0
    dhash = ''
    ocr_text = ''
    error = ''
}

try {
    Add-Type -AssemblyName System.Drawing

    $bmp = [System.Drawing.Bitmap]::FromFile($ImgPath)
    $out.width = $bmp.Width
    $out.height = $bmp.Height
    $out.valid = $true

    # Compute 64-bit perceptual difference hash (9x8 grayscale)
    $thumb = New-Object System.Drawing.Bitmap 9, 8
    $g = [System.Drawing.Graphics]::FromImage($thumb)
    $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBilinear
    $g.DrawImage($bmp, 0, 0, 9, 8)
    $g.Dispose()

    $bits = ''
    for ($y = 0; $y -lt 8; $y++) {
        for ($x = 0; $x -lt 8; $x++) {
            $c1 = $thumb.GetPixel($x, $y)
            $c2 = $thumb.GetPixel(($x + 1), $y)
            $l1 = (0.299 * $c1.R) + (0.587 * $c1.G) + (0.114 * $c1.B)
            $l2 = (0.299 * $c2.R) + (0.587 * $c2.G) + (0.114 * $c2.B)
            $bits += if ($l1 -gt $l2) { '1' } else { '0' }
        }
    }
    $thumb.Dispose()
    $bmp.Dispose()

    $hexHash = ''
    for ($i = 0; $i -lt 64; $i += 4) {
        $nibble = $bits.Substring($i, 4)
        $hexHash += [Convert]::ToInt32($nibble, 2).ToString('x')
    }
    $out.dhash = $hexHash

    # Run Windows Media OCR
    try {
        Add-Type -AssemblyName System.Runtime.WindowsRuntime
        $null = [Windows.Storage.StorageFile, Windows.Storage, ContentType=WindowsRuntime]
        $null = [Windows.Graphics.Imaging.BitmapDecoder, Windows.Graphics.Imaging, ContentType=WindowsRuntime]
        $null = [Windows.Media.Ocr.OcrEngine, Windows.Media.Ocr, ContentType=WindowsRuntime]

        $asTaskGeneric = ([System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
            $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1'
        })[0]

        function Await($WinRtTask, $ResultType) {
            $netTask = $asTaskGeneric.MakeGenericMethod($ResultType).Invoke($null, @($WinRtTask))
            $netTask.Wait(6000) | Out-Null
            $netTask.Result
        }

        $absPath = (Resolve-Path $ImgPath).Path
        $file = Await ([Windows.Storage.StorageFile]::GetFileFromPathAsync($absPath)) ([Windows.Storage.StorageFile])
        $stream = Await ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
        $decoder = Await ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
        $softBmp = Await ($decoder.GetSoftwareBitmapAsync()) ([Windows.Graphics.Imaging.SoftwareBitmap])
        $engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromUserProfileLanguages()
        if ($engine -ne $null) {
            $ocrRes = Await ($engine.RecognizeAsync($softBmp)) ([Windows.Media.Ocr.OcrResult])
            if ($ocrRes -ne $null -and $ocrRes.Text -ne $null) {
                $out.ocr_text = $ocrRes.Text.Trim()
            }
        }
        $softBmp.Dispose()
        $stream.Dispose()
    } catch {
        # OCR optional fallback; image validity & dHash already succeeded
    }
} catch {
    $out.error = $_.Exception.Message
}

$out | ConvertTo-Json -Compress
