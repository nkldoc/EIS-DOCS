package com.eis.pdf;

import static org.junit.jupiter.api.Assertions.*;

import java.io.InputStream;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.List;

import org.apache.pdfbox.pdmodel.PDDocument;
import org.apache.pdfbox.pdmodel.PDPage;
import org.apache.pdfbox.pdmodel.PDPageContentStream;
import org.apache.pdfbox.pdmodel.common.PDRectangle;
import org.apache.pdfbox.pdmodel.font.PDType1Font;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.destination.PDPageFitDestination;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.outline.PDDocumentOutline;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.outline.PDOutlineItem;
import org.apache.pdfbox.text.PDFTextStripper;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.io.TempDir;

class PdfSetMergeServiceTest {
    @TempDir Path directory;

    @Test
    void mergesReorderedPagesAndBlankPageAndAppliesBookmarks() throws Exception {
        Path first = createSource("first.pdf", List.of("first page 1", "first page 2"), true);
        Path second = createSource("second.pdf", List.of("second page 1"), false);
        Path output = directory.resolve("merged.pdf");
        var sources = List.of(
                new PdfSetMergeService.SourceDocument("first", first),
                new PdfSetMergeService.SourceDocument("second", second));
        var pages = List.of(
                new PdfSetMergeService.PageSpec("first", 1, false),
                new PdfSetMergeService.PageSpec("second", 0, false),
                PdfSetMergeService.PageSpec.blankPage(),
                new PdfSetMergeService.PageSpec("first", 0, false));
        var bookmarks = List.of(
                new PdfSetMergeService.OutputBookmark("Reordered page", 1, 0),
                new PdfSetMergeService.OutputBookmark("Child", 2, 1));

        assertEquals(4, PdfSetMergeService.merge(sources, pages, bookmarks, "merged", output));

        try (PDDocument merged = PDDocument.load(output.toFile())) {
            assertEquals(4, merged.getNumberOfPages());
            assertTrue(pageText(merged, 1).contains("first page 2"));
            assertTrue(pageText(merged, 2).contains("second page 1"));
            assertEquals(0, pageText(merged, 3).length());
            assertTrue(pageText(merged, 4).contains("first page 1"));
            assertEquals(PDRectangle.A4.getWidth(), merged.getPage(2).getMediaBox().getWidth());
            PDOutlineItem root = merged.getDocumentCatalog().getDocumentOutline().getFirstChild();
            assertEquals("Reordered page", root.getTitle());
            assertEquals("Child", root.getFirstChild().getTitle());
            assertSame(merged.getPage(1).getCOSObject(),
                    root.getFirstChild().findDestinationPage(merged).getCOSObject());
        }
    }

    @Test
    void inspectReturnsSourceBookmarksWithZeroBasedPageNumbers() throws Exception {
        Path source = createSource("bookmarks.pdf", List.of("one", "two"), true);
        var inspected = PdfSetMergeService.inspect(List.of(
                new PdfSetMergeService.SourceDocument("bookmarks", source)));

        assertEquals(2, inspected.get(0).pageCount());
        assertEquals("Chapter", inspected.get(0).bookmarks().get(0).title());
        assertEquals(1, inspected.get(0).bookmarks().get(0).pageIndex());
    }

    @Test
    void rejectsPageIndexesOutsideTheSourceDocument() throws Exception {
        Path source = createSource("source.pdf", List.of("only page"), false);
        Path output = directory.resolve("invalid.pdf");

        assertThrows(java.io.IOException.class, () -> PdfSetMergeService.merge(
                List.of(new PdfSetMergeService.SourceDocument("source", source)),
                List.of(new PdfSetMergeService.PageSpec("source", 1, false)),
                List.of(), "invalid", output));
        assertFalse(Files.exists(output));
    }

    @Test
    void rendersThaiTextOnAnA4PortraitInsertedPage() throws Exception {
        Path source = createSource("source.pdf", List.of("source page"), false);
        Path font = Path.of("src/main/webapp/lib/tcpdf/fonts/THSarabun.ttf");
        Path output = directory.resolve("text-page.pdf");

        try (InputStream thaiFont = Files.newInputStream(font)) {
            PdfSetMergeService.merge(
                    List.of(new PdfSetMergeService.SourceDocument("source", source)),
                    List.of(
                            new PdfSetMergeService.PageSpec("source", 0, false),
                            PdfSetMergeService.PageSpec.blankPage("ทดสอบข้อความ", 14, "left", "A4", "portrait")),
                    List.of(), "text-page", output, thaiFont);
        }

        try (PDDocument merged = PDDocument.load(output.toFile())) {
            assertEquals(2, merged.getNumberOfPages());
            assertEquals(PDRectangle.A4.getWidth(), merged.getPage(1).getMediaBox().getWidth());
            assertTrue(pageText(merged, 2).contains("ทดสอบข้อความ"));
        }
    }

    private Path createSource(String name, List<String> pages, boolean withBookmark) throws Exception {
        Path path = directory.resolve(name);
        try (PDDocument document = new PDDocument()) {
            for (String text : pages) {
                PDPage page = new PDPage(PDRectangle.LETTER);
                document.addPage(page);
                try (PDPageContentStream stream = new PDPageContentStream(document, page)) {
                    stream.beginText();
                    stream.setFont(PDType1Font.HELVETICA, 12);
                    stream.newLineAtOffset(40, 740);
                    stream.showText(text);
                    stream.endText();
                }
            }
            if (withBookmark) {
                PDDocumentOutline outline = new PDDocumentOutline();
                document.getDocumentCatalog().setDocumentOutline(outline);
                PDOutlineItem item = new PDOutlineItem();
                item.setTitle("Chapter");
                PDPageFitDestination destination = new PDPageFitDestination();
                destination.setPage(document.getPage(pages.size() - 1));
                item.setDestination(destination);
                outline.addLast(item);
            }
            document.save(path.toFile());
        }
        return path;
    }

    private String pageText(PDDocument document, int page) throws Exception {
        PDFTextStripper stripper = new PDFTextStripper();
        stripper.setStartPage(page);
        stripper.setEndPage(page);
        return stripper.getText(document);
    }
}
