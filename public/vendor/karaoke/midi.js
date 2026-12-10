'use strict';

function readKaraokeMidi(buffer, kar = false) {
  const view=new DataView(buffer);
  const invalid=()=>new Error('Arquivo MIDI inválido ou incompleto.');
  if (view.byteLength<14 || view.getUint32(0)!==0x4d546864) throw invalid();
  const format=view.getUint16(8), tracks=view.getUint16(10), division=view.getUint16(12);
  if (format>1 || tracks<1 || tracks>256 || !division || division&0x8000) {
    throw new Error('Use MIDI de tipo 0 ou 1 com divisão em pulsos por semínima.');
  }
  let cursor=8+view.getUint32(4), end=view.byteLength, lastTick=0, events=0, karaokeText=kar;
  if (cursor<14 || cursor>end) throw invalid();
  const tempos=[{tick:0,tempo:500000}], notes=[], lyricTracks=[];
  const utf8=new TextDecoder('utf-8',{fatal:true}), latin=new TextDecoder('windows-1252');
  const read=()=>{
    if (cursor>=end) throw invalid();
    return view.getUint8(cursor++);
  };
  const variable=()=>{
    let value=0;
    for (let i=0;i<4;i++) {
      const byte=read();
      value=128*value+(byte&127);
      if (byte<128) return value;
    }
    throw invalid();
  };
  const channelData=()=>{
    const value=read();
    if (value>=128) throw invalid();
    return value;
  };
  for (let track=0;track<tracks;track++) {
    end=view.byteLength;
    if (cursor+8>end || view.getUint32(cursor)!==0x4d54726b) throw invalid();
    const length=view.getUint32(cursor+4);
    cursor+=8;
    end=cursor+length;
    if (end>view.byteLength) throw invalid();
    let tick=0, running=0;
    const lyric=[], text=[], active=new Map(), programs=new Uint8Array(16);
    const levels=new Uint8Array(16).fill(100), balance=new Uint8Array(16).fill(64);
    const expression=new Uint8Array(16).fill(127), pedal=new Uint8Array(16);
    const held=Array.from({length:16},()=>[]);
    const finish=(note)=>notes.push({...note,until:Math.max(note.tick+1,tick)});
    while (cursor<end) {
      if (++events>180000) throw new Error('O MIDI tem eventos demais.');
      tick+=variable();
      let status=read();
      if (status<128) {
        if (!running) throw invalid();
        cursor--;
        status=running;
      }
      if (status===255) {
        const type=read(), size=variable(), start=cursor;
        cursor+=size;
        if (cursor>end) throw invalid();
        if (type===0x2f) break;
        if (type===0x51 && size===3) {
          const tempo=(view.getUint16(start)<<8)+view.getUint8(start+2);
          if (tempo>0) tempos.push({tick,tempo});
        }
        if ((type===5 || type===1) && size && size<=8192) {
          const bytes=new Uint8Array(buffer,start,size);
          let content;
          try { content=utf8.decode(bytes); } catch { content=latin.decode(bytes); }
          if (type===1 && /^@K.*KARAOKE/i.test(content)) karaokeText=true;
          if (type===5 || !content.startsWith('@')) (type===5 ? lyric : text).push({tick,content});
        }
      } else if (status===0xf0 || status===0xf7) {
        const size=variable();
        cursor+=size;
        if (cursor>end) throw invalid();
        running=0;
      } else if (status<0xf0) {
        running=status;
        const channel=status&15, command=status>>4, first=channelData();
        const second=command===12 || command===13 ? 0 : channelData();
        if (command===12) programs[channel]=first;
        if (command===11) {
          if (first===7) levels[channel]=second;
          if (first===10) balance[channel]=second;
          if (first===11) expression[channel]=second;
          if (first===64 && channel!==9) {
            pedal[channel]=second>=64;
            if (!pedal[channel]) {
              for (const note of held[channel]) finish(note);
              held[channel].length=0;
            }
          }
        }
        if (command===8 || command===9) {
          const key=channel*128+first;
          if (active.has(key)) {
            const note=active.get(key);
            if (pedal[channel]) held[channel].push(note);
            else finish(note);
            active.delete(key);
          }
          if (command===9 && second) active.set(key,{tick,pitch:first,velocity:second,channel,program:programs[channel],
            volume:levels[channel]*expression[channel]/(127*127),pan:Math.max(-1,Math.min(1,(balance[channel]-64)/63))});
        }
      } else throw invalid();
    }
    for (const note of active.values()) finish(note);
    for (const notes of held) for (const note of notes) finish(note);
    lastTick=Math.max(lastTick,tick);
    lyricTracks.push({lyric,text});
    cursor=end;
  }
  const timeline=tempos.sort((a,b)=>a.tick-b.tick);
  let previous={tick:0,time:0,tempo:500000};
  for (const entry of timeline) {
    entry.time=previous.time+(entry.tick-previous.tick)*previous.tempo/division/1e6;
    previous=entry;
  }
  function seconds(tick) {
    let low=0, high=timeline.length;
    while (low+1<high) {
      const middle=(high+low)>>1;
      if (timeline[middle].tick<=tick) low=middle;
      else high=middle;
    }
    const entry=timeline[low];
    return entry.time+(tick-entry.tick)*entry.tempo/division/1e6;
  }
  const duration=seconds(lastTick);
  if (!duration || duration>7200) throw new Error('O MIDI precisa ter duração entre 0 e 120 minutos.');
  const best=kind=>lyricTracks.reduce((longest,track)=>track[kind].length>longest.length?track[kind]:longest,[]);
  const lyrics=best('lyric');
  return {duration,notes:notes.map(note=>({...note,time:seconds(note.tick),end:Math.min(duration,seconds(note.until))})).sort((a,b)=>a.time-b.time),
    lyrics:(lyrics.length ? lyrics : karaokeText ? best('text') : []).map(token=>({time:seconds(token.tick),content:token.content}))};
}

function karaokeLyricLines(lyrics) {
  const lines=[];
  let words=[];
  const flush=()=>{
    if (words.some(word=>word.content.trim())) lines.push({time:words[0].time,words});
    words=[];
  };
  for (const lyric of lyrics) {
    if (lyric.content.startsWith('@')) continue;
    for (const [index,part] of lyric.content.split(/[\\/\r\n]/).entries()) {
      if (index) flush();
      if (!part) continue;
      if (words.length>=24) flush();
      words.push({time:lyric.time,content:part});
    }
  }
  flush();
  return lines;
}

function karaokeIndexAt(items, time) {
  let low=0, high=items.length;
  while (low<high) {
    const middle=(low+high)>>1;
    if (items[middle].time<=time) low=middle+1;
    else high=middle;
  }
  return low-1;
}
