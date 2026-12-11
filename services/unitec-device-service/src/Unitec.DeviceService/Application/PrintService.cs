using Unitec.DeviceService.Domain;
using Unitec.DeviceService.Domain.Dtos;
using Unitec.DeviceService.Infrastructure.EscPos;
using Unitec.DeviceService.Infrastructure.Printing;

namespace Unitec.DeviceService.Application;

public sealed class PrintService
{
    private readonly IPrinterDriver _driver;
    private readonly WindowsPrinterEnumerator _printers;

    public PrintService(IPrinterDriver driver, WindowsPrinterEnumerator printers)
    {
        _driver = driver;
        _printers = printers;
    }

    public PrintersResponse ListPrinters() => new(_printers.List());

    public async Task<PrintRawResponse> PrintRawAsync(PrintRawRequest request, CancellationToken ct = default)
    {
        if (string.IsNullOrWhiteSpace(request.Printer))
        {
            return new PrintRawResponse(false, "Informe o nome da impressora.");
        }

        if (string.IsNullOrWhiteSpace(request.Data))
        {
            return new PrintRawResponse(false, "Informe o payload Base64 (data).");
        }

        byte[] bytes;
        try
        {
            bytes = Convert.FromBase64String(request.Data.Trim());
        }
        catch (FormatException)
        {
            return new PrintRawResponse(false, "Base64 inválido em data.");
        }

        var copies = Math.Clamp(request.Copies <= 0 ? 1 : request.Copies, 1, 5);

        try
        {
            for (var i = 0; i < copies; i++)
            {
                await _driver.PrintRawAsync(request.Printer.Trim(), bytes, ct).ConfigureAwait(false);
            }

            return new PrintRawResponse(true, $"Impresso ({copies}x) em '{request.Printer.Trim()}'.");
        }
        catch (Exception ex)
        {
            return new PrintRawResponse(false, ex.Message);
        }
    }

    public async Task<OpenDrawerResponse> OpenDrawerAsync(OpenDrawerRequest request, CancellationToken ct = default)
    {
        if (string.IsNullOrWhiteSpace(request.Printer))
        {
            return new OpenDrawerResponse(false, "Informe o nome da impressora.");
        }

        byte[] bytes;
        if (!string.IsNullOrWhiteSpace(request.Data))
        {
            try
            {
                bytes = Convert.FromBase64String(request.Data.Trim());
            }
            catch (FormatException)
            {
                return new OpenDrawerResponse(false, "Base64 inválido em data.");
            }
        }
        else
        {
            bytes = new EscPosBuilder().Init().OpenDrawer().Build();
        }

        try
        {
            await _driver.PrintRawAsync(request.Printer.Trim(), bytes, ct).ConfigureAwait(false);
            return new OpenDrawerResponse(true, "Comando de gaveta enviado.");
        }
        catch (Exception ex)
        {
            return new OpenDrawerResponse(false, ex.Message);
        }
    }

    public Task<PrintRawResponse> PrintImageAsync(PrintImageRequest request, CancellationToken ct = default)
    {
        ct.ThrowIfCancellationRequested();

        if (string.IsNullOrWhiteSpace(request.Printer))
        {
            return Task.FromResult(new PrintRawResponse(false, "Informe o nome da impressora."));
        }

        if (request.Images is null || request.Images.Count == 0)
        {
            return Task.FromResult(new PrintRawResponse(false, "Nenhuma etiqueta para imprimir."));
        }

        if (request.Images.Count > 400)
        {
            return Task.FromResult(new PrintRawResponse(false, "A quantidade de etiquetas passa de 400."));
        }

        var images = new List<byte[]>(request.Images.Count);
        foreach (var image in request.Images)
        {
            if (string.IsNullOrWhiteSpace(image))
            {
                return Task.FromResult(new PrintRawResponse(false, "Imagem da etiqueta vazia."));
            }

            try
            {
                images.Add(Convert.FromBase64String(image.Trim()));
            }
            catch (FormatException)
            {
                return Task.FromResult(new PrintRawResponse(false, "Base64 inválido na imagem da etiqueta."));
            }
        }

        try
        {
            GdiImagePrinter.Send(request.Printer.Trim(), images, request.WidthMm, request.HeightMm);
            return Task.FromResult(new PrintRawResponse(true, $"Impresso ({images.Count}x) em '{request.Printer.Trim()}'."));
        }
        catch (Exception ex)
        {
            return Task.FromResult(new PrintRawResponse(false, ex.Message));
        }
    }

    public PrintPdfResponse PrintPdf(PrintPdfRequest request)
    {
        if (string.IsNullOrWhiteSpace(request.Printer))
        {
            return new PrintPdfResponse(false, "Informe o nome da impressora A4.");
        }

        if (string.IsNullOrWhiteSpace(request.Data))
        {
            return new PrintPdfResponse(false, "PDF vazio.");
        }

        byte[] pdfBytes;
        try
        {
            pdfBytes = Convert.FromBase64String(request.Data.Trim());
        }
        catch (FormatException)
        {
            return new PrintPdfResponse(false, "Base64 inválido no PDF.");
        }

        if (pdfBytes.Length == 0)
        {
            return new PrintPdfResponse(false, "PDF vazio.");
        }

        // Limite defensivo: DANFE multi-página não deve passar disso no caixa.
        if (pdfBytes.Length > 20 * 1024 * 1024)
        {
            return new PrintPdfResponse(false, "PDF acima de 20 MB.");
        }

        try
        {
            Infrastructure.Printing.PdfA4Printer.Send(request.Printer.Trim(), pdfBytes);
            return new PrintPdfResponse(true, $"DANFE A4 impresso em '{request.Printer.Trim()}'.");
        }
        catch (Exception ex)
        {
            return new PrintPdfResponse(false, ex.Message);
        }
    }
}
