using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Printing;

namespace Unitec.DeviceService.Infrastructure.Printing;

/// <summary>
/// Imprime PNG no tamanho físico (mm) pelo driver Windows.
/// Usado em laser/jato (HP LaserJet e semelhantes), sem RAW ESC/POS.
/// </summary>
public static class GdiImagePrinter
{
    public static void Send(string printerName, IReadOnlyList<byte[]> images, double widthMm, double heightMm)
    {
        ArgumentException.ThrowIfNullOrWhiteSpace(printerName);
        if (images.Count == 0)
        {
            throw new ArgumentException("Nenhuma imagem para imprimir.", nameof(images));
        }

        if (widthMm < 10 || heightMm < 10 || widthMm > 300 || heightMm > 300)
        {
            throw new ArgumentException("Medida da etiqueta fora do intervalo suportado.");
        }

        using var doc = new PrintDocument();
        doc.PrinterSettings.PrinterName = printerName.Trim();
        if (!doc.PrinterSettings.IsValid)
        {
            throw new InvalidOperationException($"Impressora '{printerName.Trim()}' indisponível no Windows.");
        }

        var paper = new PaperSize(
            "Unitec Etiqueta",
            Hundredths(widthMm),
            Hundredths(heightMm));

        doc.DefaultPageSettings.PaperSize = paper;
        doc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);
        doc.DefaultPageSettings.Landscape = false;
        doc.OriginAtMargins = false;
        doc.DocumentName = "Unitec Etiquetas";
        doc.PrintController = new StandardPrintController();

        var index = 0;
        doc.PrintPage += (_, e) =>
        {
            using var stream = new MemoryStream(images[index], writable: false);
            using var image = Image.FromStream(stream);
            var graphics = e.Graphics ?? throw new InvalidOperationException("Contexto gráfico da impressora indisponível.");

            graphics.PageUnit = GraphicsUnit.Millimeter;
            graphics.InterpolationMode = InterpolationMode.HighQualityBicubic;
            graphics.PixelOffsetMode = PixelOffsetMode.HighQuality;
            graphics.SmoothingMode = SmoothingMode.None;

            var originX = -(e.PageSettings.HardMarginX * 0.254f);
            var originY = -(e.PageSettings.HardMarginY * 0.254f);
            graphics.DrawImage(image, originX, originY, (float)widthMm, (float)heightMm);

            index++;
            e.HasMorePages = index < images.Count;
        };

        doc.Print();
    }

    private static int Hundredths(double mm) => Math.Max(1, (int)Math.Round(mm / 25.4 * 100.0));
}
