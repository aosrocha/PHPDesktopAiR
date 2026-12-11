'use strict';

function karaokeCatalogMetadata(name, entry) {
  if (entry?.artist && entry?.title) return {artist:entry.artist,title:entry.title};
  const parts=/^\d{6}-([^-]+)-(.+)\.[^.]+$/.exec(name);
  return parts ? {artist:parts[1],title:parts[2]} : {artist:'',title:name};
}

function karaokeCatalogSort(entries) {
  const ordering=new Intl.Collator('pt-BR',{sensitivity:'base',numeric:true});
  return [...entries].sort((a,b)=>ordering.compare(a.artist,b.artist) ||
    ordering.compare(a.title,b.title) || a.code.localeCompare(b.code));
}

function karaokeCatalogCsv(entries) {
  const cell=value=>{
    let safe=String(value);
    if (/^\s*[=+@-]/.test(safe)) safe="'"+safe;
    return '"'+safe.replaceAll('"','""')+'"';
  };
  return '\uFEFF'+[['Número','Artista / banda','Música'],...entries.map(row=>[row.code,row.artist,row.title])]
    .map(row=>row.map(cell).join(';')).join('\r\n')+'\r\n';
}

function karaokeCatalogPdf(entries) {
  const objects=['<< /Type /Catalog /Pages 2 0 R >>','',
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
  const pages=[];
  const rectangle=(x,y,w,h,color)=>color+' rg '+[x,y,w,h].join(' ')+' re f\n';
  function label(value,x,y,size,bold=false,color='.09 .20 .25') {
    const windows='€\u0081‚ƒ„…†‡ˆ‰Š‹Œ\u008dŽ\u008f\u0090‘’“”•–—˜™š›œ\u009džŸ';
    const bytes=Array.from(String(value).normalize('NFC'),character=>{
      const point=character.codePointAt(0);
      const index=windows.indexOf(character);
      return (index>=0?128+index:point>=32 && point<=255?point:63).toString(16).padStart(2,'0');
    }).join('');
    return color+' rg BT /'+(bold?'F2':'F1')+' '+size+' Tf '+x+' '+y+' Td <'+bytes+'> Tj ET\n';
  }
  function page(content) {
    const stream=objects.push('<< /Length '+content.length+' >>\nstream\n'+content+'endstream');
    const id=objects.push('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '+
      '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '+stream+' 0 R >>');
    pages.push(id+' 0 R');
  }

  page(rectangle(0,0,595,842,'.94 .98 .97')+rectangle(0,0,595,192,'.86 .94 .92')+
    rectangle(52,747,491,2,'.31 .62 .58')+
    label('PHP karaoke',53,662,58,true)+label('Catálogo de músicas',56,615,25)+
    label(entries.length+' faixa(s) em ordem de artista',56,563,14)+
    // A capsule microphone, stand and arch in the cover palette.
    'q 1 0 0 1 310 282 cm .22 .51 .49 RG 7 w 1 J\n'+
    '55 112 m 55 49 145 49 145 112 c S 100 64 m 100 26 l S 65 26 m 135 26 l S\n'+
    '.37 .65 .61 rg 75 109 m 75 176 125 176 125 109 c 125 73 75 73 75 109 c f\n'+
    '.92 .98 .96 RG 3 w 91 133 m 109 133 l S 91 122 m 109 122 l S 91 111 m 109 111 l S Q\n'+
    label('Código, artista e faixa',56,80,15,true));

  function wrap(value,max) {
    const lines=[];
    for (const word of String(value).split(/\s+/u)) {
      const parts=Array.from(word);
      while (parts.length>max) lines.push(parts.splice(0,max).join(''));
      const rest=parts.join('');
      const last=lines.at(-1);
      if (last && last.length+1+rest.length<=max) lines[lines.length-1]=last+' '+rest;
      else if (rest) lines.push(rest);
    }
    return lines.length?lines:[''];
  }
  const header=()=>rectangle(0,779,595,63,'.89 .96 .94')+label('PHP karaoke',39,807,19,true)+
    label('Catálogo por artista',382,809,12)+rectangle(39,738,517,27,'.80 .91 .88')+
    label('Número',47,748,10,true)+label('Artista / banda',112,748,10,true)+label('Música',304,748,10,true);
  let content=header(), y=736, rows=0;
  const finish=()=>page(content+rectangle(39,41,517,1,'.78 .88 .86')+label('PHP karaoke',39,24,9)+
    label('Página '+pages.length,479,24,9));
  for (const row of entries) {
    const artist=wrap(row.artist || '—',18), title=wrap(row.title,24);
    const height=Math.max(artist.length,title.length)*14+10;
    if (y-height<58) { finish(); content=header(); y=736; rows=0; }
    content+=rectangle(39,y-height,517,height,rows++%2?'.95 .98 .97':'1 1 1')+
      label(row.code,47,y-15,10,true);
    artist.forEach((line,i)=>{ content+=label(line,112,y-15-i*14,10); });
    title.forEach((line,i)=>{ content+=label(line,304,y-15-i*14,10); });
    y-=height;
  }
  if (!entries.length) content+=label('Nenhuma faixa cadastrada.',47,708,11);
  finish();
  objects[1]='<< /Type /Pages /Count '+pages.length+' /Kids ['+pages.join(' ')+'] >>';
  let pdf='%PDF-1.4\n';
  const offsets=[];
  for (const [i,object] of objects.entries()) {
    offsets.push(pdf.length);
    pdf+=(i+1)+' 0 obj\n'+object+'\nendobj\n';
  }
  const xref=pdf.length;
  pdf+='xref\n0 '+(offsets.length+1)+'\n0000000000 65535 f \n'+offsets.map(n=>String(n).padStart(10,'0')+' 00000 n \n').join('');
  return pdf+'trailer\n<< /Size '+(objects.length+1)+' /Root 1 0 R >>\nstartxref\n'+xref+'\n%%EOF\n';
}

function downloadKaraokeCatalog(entries,format) {
  const rows=karaokeCatalogSort(entries), pdf=format==='pdf';
  const file=new Blob([pdf?karaokeCatalogPdf(rows):karaokeCatalogCsv(rows)],{type:pdf?'application/pdf':'text/csv;charset=utf-8'});
  const url=URL.createObjectURL(file), link=document.createElement('a');
  link.href=url;
  link.download='catalogo-php-karaoke.'+format;
  link.click();
  setTimeout(()=>URL.revokeObjectURL(url),1000);
}
