package com.eis.pdf;

import java.io.File;
import java.io.IOException;
import java.nio.file.AtomicMoveNotSupportedException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.nio.file.StandardCopyOption;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.UUID;

import org.apache.pdfbox.io.MemoryUsageSetting;
import org.apache.pdfbox.pdmodel.PDDocument;
import org.apache.pdfbox.pdmodel.PDPage;
import org.apache.pdfbox.pdmodel.common.PDRectangle;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.destination.PDPageFitDestination;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.outline.PDDocumentOutline;
import org.apache.pdfbox.pdmodel.interactive.documentnavigation.outline.PDOutlineItem;

final class PdfSetMergeService {
    static final int MAX_SOURCES = 200;
    static final int MAX_PAGES = 2000;
    static final int MAX_BOOKMARKS = 1000;
    private static final long MAX_SOURCE_BYTES = 500L * 1024 * 1024;
    private static final long MAX_OUTPUT_BYTES = 500L * 1024 * 1024;

    record SourceDocument(String docId, Path path) {}
    record Bookmark(String title, int pageIndex, int level) {}
    record SourceInfo(String docId, int pageCount, List<Bookmark> bookmarks) {}
    record PageSpec(String docId, int pageIndex, boolean blank) {
        static PageSpec blankPage() { return new PageSpec(null, -1, true); }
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
        validateSources(sources);
        if (pages == null || pages.isEmpty() || pages.size() > MAX_PAGES) {
            throw new IOException("ต้องมีหน้า PDF รวม 1–2,000 หน้า");
        }
        if (bookmarks == null || bookmarks.size() > MAX_BOOKMARKS) {
            throw new IOException("Bookmark ต้องมีไม่เกิน 1,000 รายการ");
        }

        Map<String, SourceDocument> sourceById = new HashMap<>();
        for (SourceDocument source : sources) sourceById.put(source.docId(), source);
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
            for (int i = 0; i < pages.size(); i++) {
                PageSpec page = pages.get(i);
                if (page.blank()) {
                    PDPage blank = new PDPage(blankPageSize(merged, pages, i, loaded, sourceById));
                    PDPage reference = merged.getNumberOfPages() > 0
                            ? merged.getPage(merged.getNumberOfPages() - 1)
                            : nextSourcePage(pages, i, loaded, sourceById);
                    if (reference != null) blank.setRotation(reference.getRotation());
                    merged.addPage(blank);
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

    private static PDRectangle blankPageSize(PDDocument merged, List<PageSpec> pages, int index,
                                             Map<String, PDDocument> loaded,
                                             Map<String, SourceDocument> sourceById) throws IOException {
        PDPage reference = merged.getNumberOfPages() > 0
                ? merged.getPage(merged.getNumberOfPages() - 1)
                : nextSourcePage(pages, index, loaded, sourceById);
        if (reference == null) return PDRectangle.A4;
        PDRectangle box = reference.getMediaBox();
        return new PDRectangle(box.getWidth(), box.getHeight());
    }

    private static PDPage nextSourcePage(List<PageSpec> pages, int index,
                                         Map<String, PDDocument> loaded,
                                         Map<String, SourceDocument> sourceById) throws IOException {
        for (int i = index + 1; i < pages.size(); i++) {
            PageSpec candidate = pages.get(i);
            if (candidate.blank()) continue;
            PDDocument document = loaded.get(candidate.docId());
            if (document != null && candidate.pageIndex() >= 0
                    && candidate.pageIndex() < document.getNumberOfPages()) {
                return document.getPage(candidate.pageIndex());
            }
        }
        return null;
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
