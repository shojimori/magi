const fs=require('fs'),B=Buffer,F=48000,mix=new Float32Array(30*F),tau=Math.PI*2,s=Math.sin
function tone(at,f,d,v,bend=0,noise=0){
let prev=0
for(let i=0;i<d*F;i++){let t=i/F,x=tau*t*(f+bend*t),n=Math.random()*2-1
mix[Math.round(at*F)+i]+=v*Math.min(1,t*600)*Math.exp(-5*t/d)*((1-noise)*(s(x)+.25*s(2*x)+.1*s(3*x))+noise*(n-prev*.7));prev=n}}
function note(t,m,d,v){tone(t,440*2**((m-69)/12),d,v)}
let chords=[[50,57,61,66,69],[45,57,61,64,71],[47,54,57,62,66],[43,55,59,62,69],[40,55,59,62,66],[45,55,59,61,64],[43,55,59,62,66],[45,57,61,64,71],[50,57,61,66,69],[43,55,59,62,69],[45,55,59,61,64],[50,57,61,66,69],[47,54,57,62,66],[43,55,59,62,69],[50,57,61,66,74]]
for(let i=0;i<15;i++){let [b,...ch]=chords[i],t=i*2
for(let j=0;j<4;j++)note(t+j*.018,ch[j],i===14?2:1.6,.066)
if(i===8||i===10||i===0||i===14)continue
for(let j=0;j<8;j++){let a=t+j*.25
if(j%2===0){tone(a,100,.23,.16,-174);note(a,b-12+(j===6?7:0),.59,.16)}
if(j%4===2)tone(a,192,.17,.13,-90,.72)
tone(a,0,.065,.04,0,1)
if([0,1,3,4,6].includes(j))note(a,ch[[1,2,0,3,2,1,2,0][j]]+12,.56,.087)
if(j===3||j===6)ch.forEach(m=>note(a,m,.48,.047))
}}
for(let j=0;j<12;j++){tone(.12+j*.15,1410+j%2*310,.32,.112);tone(.12+j*.15,3080,.22,.043)}
for(let j=0;j<16;j++)tone(4+j*.25,155,.13,.14,-310,.55)
tone(16.32,1340,.12,.19,-900,.55);tone(16.46,721,.18,.27,-800,.32);tone(16.5,0,.67,.11,0,1)
for(let t of [20.45,21.14])tone(t,360,.23,.12,-660)
for(let t of [14,22,26,28]) [74,78,81,86].forEach((m,i)=>note(t+i*.105,m,1.25,.107))
let pcm=B.alloc(mix.length*2)
mix.forEach((x,i)=>pcm.writeInt16LE(Math.round(31500*Math.tanh(x*1.45)*Math.min(1,(mix.length-i)/9600)),i*2))
const cat=(...v)=>B.concat(v.map(x=>typeof x==='string'?B.from(x):x)),z=B.alloc,u=(...a)=>{let b=z(a.length*4);a.forEach((x,i)=>b.writeUInt32BE(x,i*4));return b},h=(...a)=>{let b=z(a.length*2);a.forEach((x,i)=>b.writeUInt16BE(x,i*2));return b},box=(k,...v)=>{let b=cat(...v);return cat(u(b.length+8),k,b)},full=(k,...v)=>box(k,u(0),...v)
let ft=box('ftyp','qt  ',u(0),'qt  '),frames=Array.from({length:360},(_,i)=>fs.readFileSync('frames/'+i+'.jpg')),sizes=frames.map(b=>b.length),mat=u(65536,0,0,0,65536,0,0,0,1073741824)
let media=box('mdat',...frames,pcm)
function track(video){
let rate=video?12:F,n=rate*30,hd=box('tkhd',u(7,0,0,video?1:2,0,18000),z(12),h(video?0:256,0),mat,u(video?1920*65536:0,video?1080*65536:0)),
desc=video?box('jpeg',z(6),h(1),z(16),h(1920,1080),u(72*65536,72*65536,0),h(1),B.from([4]),'JPEG',z(27),h(24,65535)):box('sowt',z(6),h(1),z(8),h(1,16,0,0),u(F*65536)),
st=box('stbl',full('stsd',u(1),desc),full('stts',u(1,n,1)),full('stsc',u(1,1,n,1)),full('stsz',u(video?0:2,n,...(video?sizes:[]))),full('stco',u(1,ft.length+8+(video?0:media.length-8-pcm.length)))),
minf=box('minf',video?box('vmhd',u(1),z(8)):full('smhd',z(4)),box('dinf',full('dref',u(1),box('url ',u(1)))),st)
return box('trak',hd,box('mdia',full('mdhd',u(0,0,rate,n),h(0,0)),full('hdlr','mhlr',video?'vide':'soun',z(13)),minf))}
let moov=box('moov',full('mvhd',u(0,0,600,18000,65536),h(256),z(10),mat,z(24),u(3)),track(true),track(false))
fs.writeFileSync('output/SUN_30s.mov',cat(ft,media,moov))
