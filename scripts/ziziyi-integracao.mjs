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
    const format = getParam("fileType") || "";
    const saveUrl = fragmentParams.get("pfmSave");
    const path = fragmentParams.get("pfmPath");
    let version = fragmentParams.get("pfmHash");
    let copyOnNextSave = false;
    let copyName = "";
    if (managed) server.useManagedDocument(format);
    const report = (status: string, message = "") => {
      if (managed) window.parent.postMessage({ app: "phpfileman-office", status, message }, location.origin);
    };`],
  ['    const editing = paramEditing === null ? true : paramEditing !== "0";', `    const editing = managed ? Boolean(saveUrl && path && version) : paramEditing !== "0";`],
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
              if (!response.ok) throw new Error("Não foi possível abrir o documento no PHPFileMan.");
              return await response.arrayBuffer();
            } catch (error) {
              if (!controller.signal.aborted) report("error", error instanceof Error ? error.message : String(error));
              throw error;
            }
          },
        });
      } else if (fileUrl && !fileId && isSameOrigin(fileUrl)) {`],
  ['            onDocumentReady(doc.title, documentType);', `            onDocumentReady(doc.title, documentType);
            report("ready", "save-copy");`],
  ['              isDirty.current = true;\n            }', `              isDirty.current = true;
              report("dirty");
            }`],
  ['          onSaveDocument: () => {\n            isDirty.current = false;', '          onSaveDocument: () => {\n            if (!managed) isDirty.current = false;'],
  ['          onSave: () => {\n            isDirty.current = false;', '          onSave: () => {\n            if (!managed) isDirty.current = false;'],
  ['          writeFile: async () => {\n            isDirty.current = false;', '          writeFile: async () => {\n            if (!managed) isDirty.current = false;'],
  ['      const result = await save(request);', `      if (managed) {
        if (!editing || !saveUrl || !path || !version) return null;
        const copy = copyOnNextSave;
        copyOnNextSave = false;
        copyName = "";
        report("saving");
        try {
          const target = new URL(saveUrl, location.origin);
          const blob = await request.data;
          if (!blob || request.ext !== format || target.origin !== location.origin) {
            throw new Error("Não foi possível produzir um documento no formato original.");
          }
          const form = new FormData();
          form.append("path", path);
          form.append("hash", version);
          form.append("document", blob, request.name);
          if (copy) target.searchParams.set("action", "writeOfficeCopy");
          const response = await fetch(target, {
            method: "POST", credentials: "same-origin",
            headers: { "X-PHPFileMan": "office-save" }, body: form,
          });
          const result = await response.json();
          if (!response.ok || !result.ok || !/^[a-f0-9]{64}$/.test(result.hash)) {
            throw new Error(result.error || "Não foi possível salvar o documento.");
          }
          if (copy && typeof result.copyName !== "string") {
            throw new Error("Atualize o PHPFileMan para salvar uma cópia.");
          }
          copyName = copy ? result.copyName : "";
          version = result.hash;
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
      report(dirty ? "saved-dirty" : "saved", copyName);
      copyName = "";
    };`],
  ["    // Download this editor's files", `    if (managed && editing) {
      window.addEventListener("message", (event) => {
        if (event.source !== window.parent || event.origin !== location.origin ||
            event.data?.app !== "phpfileman-office") return;
        if (event.data.command === "cancel-copy") {
          copyOnNextSave = false;
          return;
        }
        if (event.data.command !== "save-copy" || copyOnNextSave) return;
        const frame = document.querySelector<HTMLIFrameElement>('iframe[name="frameEditor"]');
        type SaveEngine = { asc_Save?: () => void };
        const win = frame?.contentWindow as (Window & { Asc?: { editor?: SaveEngine }; editor?: SaveEngine }) | null;
        const engine = win?.Asc?.editor ?? win?.editor;
        if (typeof engine?.asc_Save !== "function") {
          report("error", "O editor ainda não está pronto para salvar a cópia.");
          return;
        }
        copyOnNextSave = true;
        try {
          engine.asc_Save();
        } catch {
          copyOnNextSave = false;
          report("error", "Não foi possível gerar a cópia do documento.");
        }
      }, { signal: controller.signal });
    }
    // Download this editor's files`],
  ['      server.saveHandler = null;', '      server.saveHandler = null;\n      if (managed) server.onManagedSaved = null;'],
]);
