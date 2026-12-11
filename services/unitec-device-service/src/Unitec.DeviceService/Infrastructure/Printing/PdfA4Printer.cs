using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.Drawing.Printing;
using System.Runtime.InteropServices;
using Docnet.Core;
using Docnet.Core.Models;

namespace Unitec.DeviceService.Infrastructure.Printing;

/// <summary>
/// Imprime PDF em A4 retrato pelo driver Windows (sem ESC/POS).
/// Usado pelo DANFE NF-e modelo 55 — independente da impressora térmica do PDV.
/// </summary>
public static class PdfA4Printer
{
    private const double A4WidthMm = 210;
    private const double A4HeightMm = 297;

    public static void Send(string printerName, byte[] pdfBytes)
    {
        ArgumentException.ThrowIfNullOrWhiteSpace(printerName);
        if (pdfBytes is null || pdfBytes.Length == 0)
        {
            throw new ArgumentException("PDF vazio.", nameof(pdfBytes));
        }

        var pages = RenderPages(pdfBytes);
        if (pages.Count == 0)
        {
            throw new InvalidOperationException("PDF sem páginas para imprimir.");
        }

        try
        {
            PrintPages(printerName.Trim(), pages);
        }
        finally
        {
            foreach (var page in pages)
            {
                page.Dispose();
            }
        }
    }

    private static List<Image> RenderPages(byte[] pdfBytes)
    {
        // ~150 DPI: legível no DANFE sem estourar memória em Celeron/2–4 GB.
        var dimensions = new PageDimensions(1240, 1754);
        var images = new List<Image>();

        using var docReader = DocLib.Instance.GetDocReader(pdfBytes, dimensions);
        var pageCount = docReader.GetPageCount();

        for (var i = 0; i < pageCount; i++)
        {
            using var pageReader = docReader.GetPageReader(i);
            var width = pageReader.GetPageWidth();
            var height = pageReader.GetPageHeight();
            var raw = pageReader.GetImage();

            var bmp = new Bitmap(width, height, PixelFormat.Format32bppArgb);
            var rect = new Rectangle(0, 0, width, height);
            var data = bmp.LockBits(rect, ImageLockMode.WriteOnly, PixelFormat.Format32bppArgb);
            try
            {
                Marshal.Copy(raw, 0, data.Scan0, raw.Length);
            }
            finally
            {
                bmp.UnlockBits(data);
            }

            images.Add(bmp);
        }

        return images;
    }

    private static void PrintPages(string printerName, IReadOnlyList<Image> pages)
    {
        using var doc = new PrintDocument();
        doc.PrinterSettings.PrinterName = printerName;
        if (!doc.PrinterSettings.IsValid)
        {
            throw new InvalidOperationException($"Impressora '{printerName}' indisponível no Windows.");
        }

        doc.DefaultPageSettings.Landscape = false;
        doc.DefaultPageSettings.Margins = new Margins(0, 0, 0, 0);
        doc.OriginAtMargins = false;
        doc.DocumentName = "Unitec DANFE A4";
        doc.PrintController = new StandardPrintController();

        var a4 = FindA4Paper(doc.PrinterSettings);
        if (a4 is not null)
        {
            doc.DefaultPageSettings.PaperSize = a4;
        }
        else
        {
            doc.DefaultPageSettings.PaperSize = new PaperSize(
                "A4",
                Hundredths(A4WidthMm),
                Hundredths(A4HeightMm));
        }

        var index = 0;
        doc.PrintPage += (_, e) =>
        {
            var graphics = e.Graphics ?? throw new InvalidOperationException("Contexto gráfico da impressora indisponível.");
            graphics.PageUnit = GraphicsUnit.Millimeter;
            graphics.InterpolationMode = InterpolationMode.HighQualityBicubic;
            graphics.PixelOffsetMode = PixelOffsetMode.HighQuality;
            graphics.SmoothingMode = SmoothingMode.HighQuality;

            var originX = -(e.PageSettings.HardMarginX * 0.254f);
            var originY = -(e.PageSettings.HardMarginY * 0.254f);
            graphics.DrawImage(pages[index], originX, originY, (float)A4WidthMm, (float)A4HeightMm);

            index++;
            e.HasMorePages = index < pages.Count;
        };

        doc.Print();
    }

    private static PaperSize? FindA4Paper(PrinterSettings settings)
    {
        foreach (PaperSize paper in settings.PaperSizes)
        {
            if (paper.Kind == PaperKind.A4)
            {
                return paper;
            }
        }

        return null;
    }

    private static int Hundredths(double mm) => Math.Max(1, (int)Math.Round(mm / 25.4 * 100.0));
}
