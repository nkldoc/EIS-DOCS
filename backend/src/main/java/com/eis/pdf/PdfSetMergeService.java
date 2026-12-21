package com.eis.pdf;

import java.io.File;
import java.io.IOException;
import java.io.InputStream;
import java.nio.file.AtomicMoveNotSupportedException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.text.BreakIterator;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.UUID;

import org.apache.pdfbox.io.MemoryUsageSetting;
import org.apache.pdfbox.pdmodel.PDDocument;
import org.apache.pdfbox.pdmodel.PDPage;
import org.apache.pdfbox.pdmodel.PDPageContentStream;
import org.apache.pdfbox.pdmodel.common.PDRectangle;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.destination.PDPageFitDestination;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.outline.PDDocumentOutline;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.outline.PDOutlineItem;
import org.apache.pdfbox.pdmodel.font.PDFont;
import org.apache.pdfbox.pdmodel.font.PDType0Font;

final class PdfSetMergeService {
    static final int MAX_SOURCES = 200;
    static final int MAX_PAGES = 2000;
    static final int MAX_BOOKMARKS = 1000;
    private static final long MAX_SOURCE_BYTES = 500L * 1024 * 1024;
    private static final long MAX_OUTPUT_BYTES = 500L * 1024 * 1024;

    record SourceDocument(String docId, Path path) {}
    record Bookmark(String title, int pageIndex, int level) {}
    record SourceInfo(String docId, int pageCount, List<Bookmark> bookmarks) {}
    record PageSpec(String docId, int pageIndex, boolean blank, String text, int fontSize,
                    String alignment, String paperSize, String orientation) {
        PageSpec(String docId, int pageIndex, boolean blank) {
            this(docId, pageIndex, blank, "", 14, "left", "A4", "portrait");
        }
        static PageSpec blankPage() {
            return blankPage("", 14, "left", "A4", "portrait");
        }
        static PageSpec blankPage(String text, int fontSize, String alignment,
                                  String paperSize, String orientation) {
            return new PageSpec(null, -1, true, text, fontSize, alignment, paperSize, orientation);
        }
    }
    record OutputBookmark(String title, int pageNumber, int level) {}

    private PdfSetMergeService() {}

    static List<SourceInfo> inspect(List<SourceDocument> sources) throws IOException {
        validateSources(sources);
        List<SourceInfo> result = new ArrayList<>();
        long totalBytes = 0;
        for (SourceDocument source : sources) {
            File file = source.path().toFile();
            if (!file.isFile()) throw new IOException("ไม่พบ PDF ต้นทาง " + source.docId());
            totalBytes += file.length();
            if (totalBytes > MAX_SOURCE_BYTES) throw new IOException("PDF ต้นทางมีขนาดรวมเกิน 500 MB");
            try (PDDocument document = PDDocument.load(file, MemoryUsageSetting.setupTempFileOnly())) {
                if (document.getNumberOfPages() < 1 || document.getNumberOfPages() > MAX_PAGES) {
                    throw new IOException("PDF " + source.docId() + " มีจำนวนหน้าไม่อยู่ในช่วงที่รองรับ");
                }
                result.add(new SourceInfo(source.docId(), document.getNumberOfPages(),
                        readBookmarks(document)));
            } catch (IOException e) {
                throw new IOException("เปิดหรือตรวจ PDF ต้นทางไม่สำเร็จ: " + source.docId(), e);
            }
        }
        return result;
    }

    static int merge(List<SourceDocument> sources, List<PageSpec> pages,
                     List<OutputBookmark> bookmarks, String title, Path target) throws IOException {
        return merge(sources, pages, bookmarks, title, target, null);
    }

    static int merge(List<SourceDocument> sources, List<PageSpec> pages,
                     List<OutputBookmark> bookmarks, String title, Path target,
                     InputStream thaiFontStream) throws IOException {
        validateSources(sources);
        if (pages == null || pages.isEmpty() || pages.size() > MAX_PAGES) {
            throw new IOException("ต้องมีหน้า PDF รวม 1–2,000 หน้า");
        }
        if (bookmarks == null || bookmarks.size() > MAX_BOOKMARKS) {
            throw new IOException("Bookmark ต้องมีไม่เกิน 1,000 รายการ");
        }

        Map<String, SourceDocument> sourceById = new HashMap<>();
        for (SourceDocument source : sources) sourceById.put(source.docId(), source);
        for (PageSpec page : pages) validatePageSpec(page);
        Map<String, PDDocument> loaded = new HashMap<>();
        long totalBytes = 0;
        try {
            for (SourceDocument source : sources) {
                File file = source.path().toFile();
                if (!file.isFile()) throw new IOException("ไม่พบ PDF ต้นทาง " + source.docId());
                totalBytes += file.length();
                if (totalBytes > MAX_SOURCE_BYTES) throw new IOException("PDF ต้นทางมีขนาดรวมเกิน 500 MB");
                loaded.put(source.docId(), PDDocument.load(file, MemoryUsageSetting.setupTempFileOnly()));
            }
        } catch (IOException | RuntimeException e) {
            try {
                closeDocuments(loaded);
            } catch (IOException closeError) {
                e.addSuppressed(closeError);
            }
            throw e;
        }

        Path normalizedTarget = target.toAbsolutePath().normalize();
        Path parent = normalizedTarget.getParent();
        if (parent == null) {
            closeDocuments(loaded);
            throw new IOException("ตำแหน่งบันทึก PDF รวมไม่ถูกต้อง");
        }
        try {
            Files.createDirectories(parent);
            if (Files.exists(normalizedTarget)) {
                throw new java.nio.file.FileAlreadyExistsException(normalizedTarget.toString());
            }
        } catch (IOException | RuntimeException e) {
            try {
                closeDocuments(loaded);
            } catch (IOException closeError) {
                e.addSuppressed(closeError);
            }
            throw e;
        }
        Path temporary = parent.resolve(normalizedTarget.getFileName() + ".tmp-" + UUID.randomUUID());
        try (PDDocument merged = new PDDocument(MemoryUsageSetting.setupTempFileOnly())) {
            boolean hasTextPage = pages.stream().anyMatch(page -> page.blank() && !page.text().isBlank());
            PDFont thaiFont = null;
            if (hasTextPage) {
                if (thaiFontStream == null) throw new IOException("ไม่พบฟอนต์สำหรับข้อความในหน้าแทรก");
                thaiFont = PDType0Font.load(merged, thaiFontStream, true);
            }
            for (int i = 0; i < pages.size(); i++) {
                PageSpec page = pages.get(i);
                if (page.blank()) {
                    PDPage blank = new PDPage(blankPageSize(page));
                    merged.addPage(blank);
                    if (!page.text().isBlank()) drawTextPage(merged, blank, page, thaiFont);
                    continue;
                }
                SourceDocument source = sourceById.get(page.docId());
                PDDocument sourceDocument = loaded.get(page.docId());
                if (source == null || sourceDocument == null) {
                    throw new IOException("พบหน้า PDF ที่ไม่ได้อยู่ในชุดเอกสาร");
                }
                if (page.pageIndex() < 0 || page.pageIndex() >= sourceDocument.getNumberOfPages()) {
                    throw new IOException("เลขหน้า PDF ต้นทางไม่ถูกต้อง: " + source.docId());
                }
                PDPage sourcePage = sourceDocument.getPage(page.pageIndex());
                PDPage imported = merged.importPage(sourcePage);
                imported.setRotation(sourcePage.getRotation());
            }
            addBookmarks(merged, bookmarks);
            merged.getDocumentInformation().setTitle(title);
            merged.save(temporary.toFile());
        } catch (IOException | RuntimeException e) {
            Files.deleteIfExists(temporary);
            throw e;
        } finally {
            closeDocuments(loaded);
        }

        try {
            if (Files.size(temporary) > MAX_OUTPUT_BYTES) {
                throw new IOException("ไฟล์ PDF รวมมีขนาดเกิน 500 MB");
            }
            try {
                Files.move(temporary, normalizedTarget, StandardCopyOption.ATOMIC_MOVE);
            } catch (AtomicMoveNotSupportedException e) {
                Files.move(temporary, normalizedTarget);
            }
        } finally {
            Files.deleteIfExists(temporary);
        }
        return pages.size();
    }

    private static void validatePageSpec(PageSpec page) throws IOException {
        if (page == null) throw new IOException("ข้อมูลหน้า PDF ไม่ถูกต้อง");
        if (!page.blank()) return;
        if (page.text() == null || page.text().length() > 5000
                || page.fontSize() < 8 || page.fontSize() > 48
                || !List.of("left", "center", "right").contains(page.alignment())
                || !List.of("A4", "LETTER").contains(page.paperSize())
                || !List.of("portrait", "landscape").contains(page.orientation())) {
            throw new IOException("ข้อความหรือรูปแบบหน้าแทรกไม่ถูกต้อง");
        }
    }

    private static PDRectangle blankPageSize(PageSpec page) {
        PDRectangle base = "LETTER".equals(page.paperSize()) ? PDRectangle.LETTER : PDRectangle.A4;
        return "landscape".equals(page.orientation())
                ? new PDRectangle(base.getHeight(), base.getWidth())
                : new PDRectangle(base.getWidth(), base.getHeight());
    }

    private static void drawTextPage(PDDocument document, PDPage page, PageSpec spec, PDFont font)
            throws IOException {
        String normalized = spec.text().replace("\r\n", "\n").replace('\r', '\n').replace("\t", "    ");
        normalized = normalized.replaceAll("[\\p{Cntrl}&&[^\\n]]", "");
        float fontSize = spec.fontSize();
        float margin = 36;
        float maxWidth = page.getMediaBox().getWidth() - margin * 2;
        float leading = fontSize * 1.35f;
        List<String> lines = wrapText(normalized, font, fontSize, maxWidth);
        float y = page.getMediaBox().getHeight() - margin - fontSize;
        if (y - Math.max(0, lines.size() - 1) * leading < margin) {
            throw new IOException("ข้อความยาวเกินหนึ่งหน้า กรุณาลดข้อความหรือขนาดตัวอักษร");
        }
        try (PDPageContentStream stream = new PDPageContentStream(document, page)) {
            for (String line : lines) {
                float textWidth = font.getStringWidth(line) / 1000f * fontSize;
                float x = switch (spec.alignment()) {
                    case "center" -> Math.max(margin, (page.getMediaBox().getWidth() - textWidth) / 2);
                    case "right" -> Math.max(margin, page.getMediaBox().getWidth() - margin - textWidth);
                    default -> margin;
                };
                stream.beginText();
                stream.setFont(font, fontSize);
                stream.newLineAtOffset(x, y);
                stream.showText(line);
                stream.endText();
                y -= leading;
            }
        }
    }

    private static List<String> wrapText(String text, PDFont font, float fontSize, float maxWidth)
            throws IOException {
        List<String> lines = new ArrayList<>();
        for (String paragraph : text.split("\\n", -1)) {
            if (paragraph.isEmpty()) {
                lines.add("");
                continue;
            }
            BreakIterator words = BreakIterator.getLineInstance(Locale.forLanguageTag("th-TH"));
            words.setText(paragraph);
            StringBuilder line = new StringBuilder();
            int start = words.first();
            for (int end = words.next(); end != BreakIterator.DONE; start = end, end = words.next()) {
                String part = paragraph.substring(start, end);
                if (line.length() > 0 && textWidth(font, line + part, fontSize) > maxWidth) {
                    lines.add(line.toString().stripTrailing());
                    line.setLength(0);
                }
                if (textWidth(font, part, fontSize) > maxWidth) {
                    if (line.length() > 0) {
                        lines.add(line.toString().stripTrailing());
                        line.setLength(0);
                    }
                    wrapLongPart(part, font, fontSize, maxWidth, line, lines);
                } else {
                    line.append(part);
                }
            }
            if (line.length() > 0) lines.add(line.toString().stripTrailing());
        }
        return lines;
    }

    private static void wrapLongPart(String part, PDFont font, float fontSize, float maxWidth,
                                     StringBuilder line, List<String> lines) throws IOException {
        BreakIterator characters = BreakIterator.getCharacterInstance(Locale.forLanguageTag("th-TH"));
        characters.setText(part);
        int start = characters.first();
        for (int end = characters.next(); end != BreakIterator.DONE; start = end, end = characters.next()) {
            String character = part.substring(start, end);
            if (line.length() > 0 && textWidth(font, line + character, fontSize) > maxWidth) {
                lines.add(line.toString().stripTrailing());
                line.setLength(0);
            }
            line.append(character);
        }
    }

    private static float textWidth(PDFont font, String text, float fontSize) throws IOException {
        return font.getStringWidth(text) / 1000f * fontSize;
    }

    private static void validateSources(List<SourceDocument> sources) throws IOException {
        if (sources == null || sources.isEmpty() || sources.size() > MAX_SOURCES) {
            throw new IOException("เลือก PDF ต้นทาง 1–200 ฉบับ");
        }
        Map<String, Boolean> seen = new HashMap<>();
        for (SourceDocument source : sources) {
            if (source == null || source.docId() == null || source.docId().isBlank()
                    || source.path() == null || seen.put(source.docId(), Boolean.TRUE) != null) {
                throw new IOException("ข้อมูล PDF ต้นทางไม่ถูกต้องหรือซ้ำกัน");
            }
        }
    }

    private static List<Bookmark> readBookmarks(PDDocument document) throws IOException {
        List<Bookmark> result = new ArrayList<>();
        PDDocumentOutline outline = document.getDocumentCatalog().getDocumentOutline();
        if (outline != null) readBookmarkChildren(outline.getFirstChild(), document, 0, result);
        return result;
    }

    private static void readBookmarkChildren(PDOutlineItem item, PDDocument document, int level,
                                             List<Bookmark> result) throws IOException {
        if (level > 20) throw new IOException("โครงสร้าง Bookmark ซ้อนลึกเกินกำหนด");
        for (PDOutlineItem current = item; current != null; current = current.getNextSibling()) {
            PDPage page = current.findDestinationPage(document);
            if (page != null) {
                int pageIndex = pageIndex(document, page);
                if (pageIndex >= 0 && !current.getTitle().isBlank()) {
                    result.add(new Bookmark(current.getTitle(), pageIndex, level));
                    if (result.size() > MAX_BOOKMARKS) throw new IOException("PDF มี Bookmark เกิน 1,000 รายการ");
                }
            }
            readBookmarkChildren(current.getFirstChild(), document, level + 1, result);
        }
    }

    private static int pageIndex(PDDocument document, PDPage target) {
        for (int i = 0; i < document.getNumberOfPages(); i++) {
            if (document.getPage(i).getCOSObject() == target.getCOSObject()) return i;
        }
        return -1;
    }

    private static void addBookmarks(PDDocument document, List<OutputBookmark> bookmarks)
            throws IOException {
        PDDocumentOutline outline = new PDDocumentOutline();
        document.getDocumentCatalog().setDocumentOutline(outline);
        List<PDOutlineItem> ancestors = new ArrayList<>();
        for (OutputBookmark bookmark : bookmarks) {
            if (bookmark == null || bookmark.title() == null || bookmark.title().isBlank()) {
                throw new IOException("ชื่อ Bookmark ต้องไม่เว้นว่าง");
            }
            if (bookmark.pageNumber() < 1 || bookmark.pageNumber() > document.getNumberOfPages()) {
                throw new IOException("เลขหน้า Bookmark ไม่ถูกต้อง: " + bookmark.title());
            }
            PDOutlineItem item = new PDOutlineItem();
            item.setTitle(bookmark.title().trim());
            PDPageFitDestination destination = new PDPageFitDestination();
            destination.setPage(document.getPage(bookmark.pageNumber() - 1));
            item.setDestination(destination);

            int level = Math.max(0, Math.min(bookmark.level(), 5));
            level = Math.min(level, ancestors.size());
            while (ancestors.size() > level) ancestors.remove(ancestors.size() - 1);
            if (level == 0) outline.addLast(item);
            else ancestors.get(level - 1).addLast(item);
            ancestors.add(item);
        }
        outline.openNode();
    }

    private static void closeDocuments(Map<String, PDDocument> documents) throws IOException {
        IOException failure = null;
        for (PDDocument document : documents.values()) {
            try {
                document.close();
            } catch (IOException e) {
                if (failure == null) failure = e;
                else failure.addSuppressed(e);
            }
        }
        if (failure != null) throw failure;
    }
}
