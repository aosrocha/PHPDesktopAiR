import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const source = process.argv[2];
if (!source) throw new Error('Informe o diretório do código-fonte do ZIZIYI.');

function patch(path, changes) {
  const file = resolve(source, path);
  let text = readFileSync(file, 'utf8').replace(/\r\n/g, '\n');
  for (const [before, after] of changes) {
    if (text.split(before).length !== 2) throw new Error(`Revisão incompatível: ${path}`);
    text = text.replace(before, () => after);
  }
  writeFileSync(file, text);
}

patch('src/utils/editor/server.ts', [
  ['Promise<SaveResult>) | null = null;', 'Promise<SaveResult | true>) | null = null;'],
  ['  private persist = typeof indexedDB !== "undefined";', `  private persist = typeof indexedDB !== "undefined";
  private managedFormat = "";
  private managedExportAt = 0;

  expectManagedSaveAs() { this.managedExportAt = Date.now(); }
  cancelManagedSaveAs() { this.managedExportAt = 0; }
  onManagedSaved: ((dirty: boolean) => void) | null = null;

  useManagedDocument(format: string) {
    this.persist = false;
    this.managedFormat = format;
  }`],
  ['          if (saved) this.markSaved(id, revision, saved);', `          if (saved === true) {
            if (this.id === id) {
              this.saved = { revision, at: Date.now() };
              this.onSaveStateChange?.();
              this.onManagedSaved?.(this.getSaveState().unsaved);
            }
          } else if (saved) this.markSaved(id, revision, saved);`],
  ['    const intent: ExportIntent =\n      isPdf', `    const managedExport = !isPdf && now - this.managedExportAt < 60_000;
    this.managedExportAt = 0;
    const intent: ExportIntent = managedExport ? "save" :
      isPdf`],
  ['const fileTo = isPdfSave', 'let fileTo = isPdfSave'],
  ['const formatTo = cmd.outputformat;', 'let formatTo = cmd.outputformat;'],
  ['      const { intent, imageExport } = this.downloadJob;', `      const { intent, imageExport } = this.downloadJob;
      if (intent === "save" && this.managedFormat) {
        const formats: Record<string, number> = {
          docx: AvsFileType.AVS_FILE_DOCUMENT_DOCX,
          xlsx: AvsFileType.AVS_FILE_SPREADSHEET_XLSX,
          pptx: AvsFileType.AVS_FILE_PRESENTATION_PPTX,
          odt: AvsFileType.AVS_FILE_DOCUMENT_ODT,
          ods: AvsFileType.AVS_FILE_SPREADSHEET_ODS,
          odp: AvsFileType.AVS_FILE_PRESENTATION_ODP,
        };
        if (formats[this.managedFormat]) {
          fileTo = "doc." + this.managedFormat;
          formatTo = formats[this.managedFormat];
        }
      }`],
]);

patch('src/components/editor/page.tsx', [
  ['    const paramEditing = getParam("editing");', `    const paramEditing = getParam("editing");
    const managed = fragmentParams.get("pfm") === "1";
    const format = getParam("fileType") || newDoc || "";
    const saveUrl = fragmentParams.get("pfmSave");
    let path = fragmentParams.get("pfmPath");
    let version = fragmentParams.get("pfmHash");
    let copyOnNextSave = false;
    let copyName = "";
    type SaveDestination = { directory: string; name: string };
    type SavedLocation = { path: string | null; name: string };
    let saveAsTarget: SaveDestination | null = null;
    let responseDestination: ((target: SaveDestination | null) => void) | null = null;
    let savedLocation: SavedLocation | undefined;
    if (managed) server.useManagedDocument(format);
    const report = (status: string, message = "", saved?: SavedLocation) => {
      if (managed) window.parent.postMessage({ app: "phpfileman-office", status, message, saved }, location.origin);
    };`],
  ['    const editing = paramEditing === null ? true : paramEditing !== "0";', `    const editing = managed ? Boolean(saveUrl && ((path && version) || newDoc)) : paramEditing !== "0";`],
  ['        editorConfig: {\n          lang,', `        editorConfig: {
          lang,
          ...(managed ? { mode: editing ? "edit" : "view" } : {}),`],
  ['      } else if (fileUrl && !fileId && isSameOrigin(fileUrl)) {', `      } else if (managed && fileUrl && isSameOrigin(fileUrl)) {
        server.openUrl(fileUrl, {
          fileType: format,
          fileName: getParam("fileName") || "",
          signal: controller.signal,
          loader: async (url) => {
            try {
              const response = await fetch(url, { signal: controller.signal, credentials: "same-origin" });
              if (!response.ok) throw new Error("Não foi possível abrir o documento no PHPDesktopAiR.");
              return await response.arrayBuffer();
            } catch (error) {
              if (!controller.signal.aborted) report("error", error instanceof Error ? error.message : String(error));
              throw error;
            }
          },
        });
      } else if (fileUrl && !fileId && isSameOrigin(fileUrl)) {`],
  ['            onDocumentReady(doc.title, documentType);', `            onDocumentReady(doc.title, documentType);
            report("ready", "save-copy save-as");`],
  ['              isDirty.current = true;\n            }', `              isDirty.current = true;
              report("dirty");
            }`],
  ['          onSaveDocument: () => {\n            isDirty.current = false;', '          onSaveDocument: () => {\n            if (!managed) isDirty.current = false;'],
  ['          onSave: () => {\n            isDirty.current = false;', '          onSave: () => {\n            if (!managed) isDirty.current = false;'],
  ['          writeFile: async () => {\n            isDirty.current = false;', '          writeFile: async () => {\n            if (!managed) isDirty.current = false;'],
  ['      const result = await save(request);', `      if (managed) {
        if (!editing || !saveUrl) return null;
        const copy = copyOnNextSave;
        copyOnNextSave = false;
        copyName = "";
        savedLocation = undefined;
        let destination = saveAsTarget;
        saveAsTarget = null;
        if (!destination && (!path || !version)) {
          destination = await new Promise<SaveDestination | null>((resolve) => {
            responseDestination = resolve;
            report("choose-destination");
          });
          if (!destination) {
            report("cancelled");
            return null;
          }
        }
        report("saving");
        try {
          const target = new URL(saveUrl, location.origin);
          const blob = await request.data;
          if (!blob || request.ext !== format || target.origin !== location.origin) {
            throw new Error("Não foi possível produzir um documento no formato original.");
          }
          const form = new FormData();
          form.append("document", blob, request.name);
          if (destination) {
            target.searchParams.set("action", "writeOfficeAs");
            form.append("directory", destination.directory);
            form.append("name", destination.name);
            form.append("format", format);
          } else {
            form.append("path", path ?? "");
            form.append("hash", version ?? "");
            if (copy) target.searchParams.set("action", "writeOfficeCopy");
          }
          const response = await fetch(target, {
            method: "POST", credentials: "same-origin",
            headers: { "X-PHPFileMan": "office-save" }, body: form,
          });
          const result = await response.json();
          if (!response.ok || !result.ok || !/^[a-f0-9]{64}$/.test(result.hash)) {
            throw new Error(result.error || "Não foi possível salvar o documento.");
          }
          if (copy && typeof result.copyName !== "string") {
            throw new Error("Atualize o PHPDesktopAiR para salvar uma cópia.");
          }
          copyName = copy ? result.copyName : "";
          if (destination) {
            if (typeof result.name !== "string" || (!result.remote && typeof result.vpath !== "string")) {
              throw new Error("O servidor não informou o destino do arquivo.");
            }
            path = result.remote ? null : result.vpath;
            savedLocation = { path, name: result.name };
          }
          version = path ? result.hash : null;
          return true;
        } catch (error) {
          report("error", error instanceof Error ? error.message : String(error));
          return null;
        }
      }
      const result = await save(request);`],
  ['    server.onEdited = () => thumbnails?.markEdited();', `    server.onEdited = () => thumbnails?.markEdited();
    if (managed) server.onManagedSaved = (dirty) => {
      isDirty.current = dirty;
      report(dirty ? "saved-dirty" : "saved", copyName, savedLocation);
      copyName = "";
      savedLocation = undefined;
    };`],
  ["    // Download this editor's files", `    if (managed && editing) {
      window.addEventListener("message", (event) => {
        if (event.source !== window.parent || event.origin !== location.origin ||
            event.data?.app !== "phpfileman-office") return;
        if (event.data.command === "cancel-save-as") {
          saveAsTarget = null;
          server.cancelManagedSaveAs();
          return;
        }
        if (event.data.command === "cancel-copy") {
          copyOnNextSave = false;
          return;
        }
        const data = event.data;
        const destination = data.target && typeof data.target.directory === "string" &&
          typeof data.target.name === "string" ? data.target as SaveDestination : null;
        if (data.command === "destination") {
          const resolve = responseDestination;
          responseDestination = null;
          resolve?.(destination);
          return;
        }
        const saveAs = data.command === "save-as" && destination !== null;
        if ((!saveAs && data.command !== "save-copy") || copyOnNextSave || saveAsTarget) return;
        const frame = document.querySelector<HTMLIFrameElement>('iframe[name="frameEditor"]');
        type SaveEngine = { asc_Save?: () => void; asc_DownloadAs?: (options: unknown) => void };
        type SaveApi = { editor?: SaveEngine; asc_CDownloadOptions?: new (format: number) => unknown; c_oAscFileType?: Record<string, number> };
        const win = frame?.contentWindow as (Window & { Asc?: SaveApi; editor?: SaveEngine }) | null;
        const engine = win?.Asc?.editor ?? win?.editor;
        if (typeof engine?.asc_Save !== "function") {
          report("error", "O editor ainda não está pronto para salvar a cópia.");
          return;
        }
        try {
          if (saveAs) {
            const asc = win?.Asc;
            const exportNames: Record<string, string> = { docx: "DOCX", odt: "DOCX", xlsx: "XLSX", ods: "XLSX", pptx: "PPTX", odp: "PPTX" };
            const exportName = exportNames[format];
            const exportFormat = exportName && asc?.c_oAscFileType?.[exportName];
            if (!exportFormat || !asc?.asc_CDownloadOptions || typeof engine.asc_DownloadAs !== "function") {
              throw new Error("Exportação indisponível");
            }
            saveAsTarget = destination;
            server.expectManagedSaveAs();
            engine.asc_DownloadAs(new asc.asc_CDownloadOptions(exportFormat));
          } else {
            copyOnNextSave = true;
            engine.asc_Save();
          }
        } catch {
          saveAsTarget = null;
          copyOnNextSave = false;
          server.cancelManagedSaveAs();
          report("error", "Não foi possível gerar o documento para salvar.");
        }
      }, { signal: controller.signal });
    }
    // Download this editor's files`],
  ['      server.saveHandler = null;', '      server.saveHandler = null;\n      if (managed) server.onManagedSaved = null;'],
]);
