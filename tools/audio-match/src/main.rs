use rusty_chromaprint::{match_fingerprints, Configuration};
use std::io::{self, Read};

fn main() -> Result<(), Box<dyn std::error::Error>> {
    let config = Configuration::preset_test2();
    let mut text = String::new();
    io::stdin().take(65537).read_to_string(&mut text)?;
    if text.len() > 65536 { return Err("input budget".into()); }
    let mut lines = text.lines();
    let mut read = || -> Result<Vec<u32>, Box<dyn std::error::Error>> {
        let values = lines.next().ok_or("missing input")?.split(',')
            .map(str::parse).collect::<Result<Vec<u32>, _>>()?;
        if !(64..=2424).contains(&values.len()) { return Err("item budget".into()); }
        Ok(values)
    };
    let (a,b) = (read()?,read()?);
    if lines.next().is_some() { return Err("extra input".into()); }
    let segments = match_fingerprints(&a, &b, &config).map_err(|_| "match failed")?;
    println!("f27-v1 0.3.0 {} {}",config.item_duration_in_seconds(),config.delay());
    for s in segments {
        println!("{} {} {} {}",s.offset1,s.offset2,s.items_count,s.score);
    }
    Ok(())
}
